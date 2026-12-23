<?php
// +----------------------------------------------------------------------
// | TOPThink [ WE CAN DO IT JUST THINK ]
// +----------------------------------------------------------------------
// | Copyright (c) 2011 http://topthink.com All rights reserved.
// +----------------------------------------------------------------------
// | Licensed ( http://www.apache.org/licenses/LICENSE-2.0 )
// +----------------------------------------------------------------------
// | Author: liu21st <liu21st@gmail.com>
// +----------------------------------------------------------------------

namespace think\log\driver;

class File
{
    /** At most one append stream per driver, never a map of destinations. */
    private $stream = null;
    private string $streamPath = '';
    private int $streamPid = 0;

    public function __clone()
    {
        // Do not close the original driver's stream.
        $this->stream = null;
    }

    protected $config = [
        'log_time_format' => ' c ',
        'log_file_size' => 2097152,
        'log_path' => '',
    ];

    // 实例化并传入参数
    public function __construct($config = [])
    {
        $this->config = array_merge($this->config, $config);
    }

    /**
     * 日志写入接口
     * @access public
     * @param string $log 日志信息
     * @param string $destination 写入目标
     * @return void
     */
    public function write($log, $destination = '')
    {
        $now = date($this->config['log_time_format']);
        if (empty($destination)) {
            $destination = $this->config['log_path'] . date('y_m_d') . '.log';
        }
        $logDir = dirname($destination);
        // A stable directory lock also covers first-use mkdir and survives rotation.
        $lockPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'teamones-log-' . sha1($logDir) . '.lock';
        $lock = fopen($lockPath, 'c');
        if ($lock === false) {
            throw new \RuntimeException('Cannot open log directory lock: ' . $logDir);
        }
        $locked = false;
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new \RuntimeException('Cannot lock log directory: ' . $logDir);
            }
            $locked = true;
            if (!is_dir($logDir) && !mkdir($logDir, 0755, true)) {
                throw new \RuntimeException('Cannot create log directory: ' . $logDir);
            }
            clearstatcache(true, $destination);
            if (is_file($destination) && floor($this->config['log_file_size']) <= filesize($destination)) {
                $this->closeStream();
                // Several workers can exceed the size limit within the same second.
                $backup = $logDir . DIRECTORY_SEPARATOR . time() . '-' . bin2hex(random_bytes(6)) . '-' . basename($destination);
                if (!rename($destination, $backup)) {
                    throw new \RuntimeException('Cannot rotate log file: ' . $destination);
                }
            }
            $record = "[{$now}] \r\n{$log}\r\n";
            // is_writable() checks real IDs; opening the path uses effective IDs.
            if (PHP_OS_FAMILY === 'Linux' && PHP_SAPI === 'cli' && str_starts_with($destination, '/')
                && function_exists('posix_getuid') && function_exists('posix_geteuid')
                && function_exists('posix_getgid') && function_exists('posix_getegid')
                && posix_getuid() === posix_geteuid() && posix_getgid() === posix_getegid()
                && (is_file($destination) || !file_exists($destination))) {
                $this->append($destination, $record);
            } else {
                $this->closeStream();
                if (!error_log($record, 3, $destination)) {
                    throw new \RuntimeException('Cannot write log file: ' . $destination);
                }
            }
        } catch (\Throwable $error) {
            $this->closeStream();
            throw $error;
        } finally {
            if ($locked) {
                flock($lock, LOCK_UN);
            }
            fclose($lock);
        }
    }

    /** Called under the directory lock. Another worker may have rotated the file. */
    private function append(string $path, string $record): void
    {
        $pid = getmypid();
        if (is_resource($this->stream)) {
            $current = $this->streamPath === $path && $this->streamPid === $pid && is_file($path)
                && is_writable($path) ? stat($path) : false;
            $opened = $current ? fstat($this->stream) : false;
            if (!$opened || !$current['ino'] || $current['ino'] !== $opened['ino']
                || $current['dev'] !== $opened['dev']) {
                $this->closeStream();
            }
        }
        if (!is_resource($this->stream)) {
            $this->stream = fopen($path, 'ab');
            if (!$this->stream) {
                throw new \RuntimeException('Cannot open log file: ' . $path);
            }
            $this->streamPath = $path;
            $this->streamPid = $pid;
        }
        $offset = 0;
        $length = strlen($record);
        while ($offset < $length) {
            $written = fwrite($this->stream, $offset ? substr($record, $offset) : $record);
            if (!$written) {
                throw new \RuntimeException('Cannot write log file: ' . $path);
            }
            $offset += $written;
        }
        if (!fflush($this->stream)) {
            throw new \RuntimeException('Cannot flush log file: ' . $path);
        }
    }

    private function closeStream(): void
    {
        if (is_resource($this->stream)) {
            fclose($this->stream);
        }
        $this->stream = null;
    }
}
