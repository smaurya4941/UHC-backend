<?php

namespace App\Console\Concerns;

/**
 * Report lines for commands that are read by a person on a server.
 *
 * Some hosting panels (Plesk's Laravel Toolkit and its Scheduled Task result) show only the error stream when PHP
 * prints start-up warnings, which hides normal command output. `--stderr` sends the report to the error stream too
 * (plain text, no colours) so it is always visible. Without the option the output is the normal coloured one.
 */
trait WritesReport
{
    /** @param 'info'|'comment'|'error'|null $style */
    protected function say(string $text = '', ?string $style = null): void
    {
        if ($this->option('stderr')) {
            fwrite(STDERR, preg_replace('/<\/?[a-z=;]+>/i', '', $text)."\n");

            return;
        }
        $this->line($style && $text !== '' ? "<{$style}>{$text}</{$style}>" : $text);
    }
}
