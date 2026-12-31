<?php

namespace App\Actions\MailProvider;

use App\Models\MailProvider;
use Throwable;

class FormatMailError
{
    /**
     * @return array{message: string, exception: class-string, trace: string}
     */
    public function handle(Throwable $e, ?MailProvider $provider = null): array
    {
        $message = $provider ? $provider->redact($e->getMessage()) : $e->getMessage();

        return [
            'message' => mb_scrub($message),
            'exception' => $e::class,
            'trace' => $this->trace($e),
        ];
    }

    private function trace(Throwable $e): string
    {
        $lines = [$e->getFile().':'.$e->getLine()];

        foreach ($e->getTrace() as $index => $frame) {
            $location = isset($frame['file']) ? $frame['file'].':'.($frame['line'] ?? 0) : '[internal function]';
            $lines[] = "#{$index} {$location} ".($frame['class'] ?? '').($frame['type'] ?? '').$frame['function'].'()';
        }

        return str_replace(base_path().DIRECTORY_SEPARATOR, '', implode("\n", $lines));
    }
}
