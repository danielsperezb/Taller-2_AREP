<?php

declare(strict_types=1);

namespace DisneyMailAnalyzer;

final class Logger
{
    private string $file;
    private bool $echo;

    public function __construct(string $file, bool $echo = true)
    {
        $this->file = $file;
        $this->echo = $echo;
        $dir = dirname($file);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
    }

    public function info(string $message): void
    {
        $this->write('INFO', $message);
    }

    public function warn(string $message): void
    {
        $this->write('WARN', $message);
    }

    public function error(string $message): void
    {
        $this->write('ERROR', $message);
    }

    public function debug(string $message): void
    {
        $this->write('DEBUG', $message);
    }

    private function write(string $level, string $message): void
    {
        $safe = PrivacyMasker::maskSecretsInText($message);
        $line = sprintf("[%s] %s %s\n", date('c'), $level, $safe);
        file_put_contents($this->file, $line, FILE_APPEND);
        if ($this->echo && $level !== 'DEBUG') {
            // consola solo mensajes no debug detallados
        }
    }
}
