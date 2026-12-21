<?php

declare(strict_types=1);

namespace Jkudish\LaravelAiLibrarium\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use Jkudish\LaravelAiLibrarium\Run;
use JsonException;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

abstract class LibrariumCommand extends Command
{
    public const int EXIT_INVALID = 2;

    public const int EXIT_NOT_FOUND = 3;

    public const int EXIT_PARTIAL = 4;

    public const int EXIT_RESEARCH_FAILED = 5;

    protected function agentMode(): bool
    {
        return (bool) $this->option('json');
    }

    protected function writeRun(Run $run): int
    {
        if ($this->agentMode()) {
            $this->writeJson($run->toArray());
        } else {
            $this->line($run->id().' '.$run->status());
            foreach ($run->toArray()['results'] as $result) {
                $this->line($result['source'].': '.$result['status']);
                if ($result['answer'] !== null) {
                    $this->writeProviderText($result['answer']);
                }
            }
            if ($run->status() === 'running') {
                $this->line('Return with: php artisan librarium:show '.$run->id());
            }
        }

        return match ($run->status()) {
            'failed' => self::EXIT_RESEARCH_FAILED,
            'partial' => self::EXIT_PARTIAL,
            default => self::SUCCESS,
        };
    }

    protected function writeProviderText(string $text): void
    {
        $text = preg_replace('/[\x00-\x08\x0B-\x1F\x7F-\x9F]/u', '', $text) ?? '';
        $this->output->writeln($text, OutputInterface::OUTPUT_RAW);
    }

    /** @param array<string, mixed> $value */
    protected function writeJson(array $value): void
    {
        try {
            $json = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException) {
            throw new JsonException('The command output could not be encoded.');
        }

        $this->output->getOutput()->setDecorated(false);
        $this->output->writeln($json, OutputInterface::OUTPUT_RAW);
    }

    protected function reportInvalid(ValidationException $exception): int
    {
        return $this->reportError(
            collect($exception->errors())->flatten()->filter(fn (mixed $message): bool => is_string($message))->implode(' '),
            self::EXIT_INVALID,
        );
    }

    protected function reportUnexpected(Throwable $exception): int
    {
        report($exception);

        return $this->reportError('The Librarium command could not be completed.', self::FAILURE);
    }

    protected function reportError(string $message, int $exitCode): int
    {
        $safeMessage = $this->safeMessage($message);

        if ($this->agentMode()) {
            $output = $this->output->getOutput();
            $output->setDecorated(false);

            if ($output instanceof ConsoleOutputInterface) {
                $output->getErrorOutput()->writeln($safeMessage, OutputInterface::OUTPUT_RAW);
            }

            return $exitCode;
        }

        $this->components->error($safeMessage);

        return $exitCode;
    }

    private function safeMessage(string $message): string
    {
        $message = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $message) ?? '';
        $message = trim(preg_replace('/\s+/u', ' ', $message) ?? '');

        if ($message === '') {
            return 'The Librarium command could not be completed.';
        }

        return mb_strimwidth($message, 0, 500, '…');
    }
}
