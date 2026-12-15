<?php

namespace App\Console\Commands;

use App\Services\SyntheticDemoNotificationGenerator;
use Illuminate\Console\Command;
use Throwable;

class GenerateSyntheticDemoNotifications extends Command
{
    protected $signature = 'sps:demo-notifications
        {--apply : Create the fixed, dataset-owned synthetic in-app notifications}
        {--confirm : Explicitly request a write; an exact typed phrase is still required}';

    protected $description = 'Preview or create fictitious in-app notifications for the active SPS demo dataset';

    public function handle(SyntheticDemoNotificationGenerator $generator): int
    {
        try {
            if (! $this->option('apply')) {
                return $this->report($generator->preview());
            }

            if (! config('demo_mode.enabled') || ! $this->option('confirm') || ! $this->input->isInteractive()) {
                throw new \RuntimeException('Interactive Demo Mode confirmation is required.');
            }
            $this->warn('DEMO DATA — SYNTHETIC ONLY. This creates only fixed, fictitious in-app notices for the active dataset.');
            if (! hash_equals('APPLY SPS SYNTHETIC DEMO NOTIFICATIONS V1', (string) $this->ask('Type the exact confirmation phrase to continue'))) {
                throw new \RuntimeException('Confirmation did not match.');
            }

            return $this->report($generator->apply());
        } catch (Throwable) {
            $this->error('DEMO notification operation refused or failed safely. No credentials or exception details are shown.');

            return self::FAILURE;
        }
    }

    /** @param array<string, mixed> $summary */
    private function report(array $summary): int
    {
        $this->line('DEMO DATA — SYNTHETIC ONLY');
        foreach ($summary as $key => $value) {
            $formatted = is_array($value)
                ? json_encode($value, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)
                : (is_bool($value) ? ($value ? 'yes' : 'no') : (string) $value);
            $this->line($key.': '.$formatted);
        }

        return self::SUCCESS;
    }
}
