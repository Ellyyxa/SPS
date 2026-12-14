<?php

namespace App\Console\Commands;

use App\Services\SyntheticDemoDatasetGenerator;
use Illuminate\Console\Command;
use Throwable;

class GenerateSyntheticDemoData extends Command
{
    protected $signature = 'sps:demo-data
        {--apply : Apply the reviewed synthetic dataset after interactive confirmation}
        {--cleanup= : Preview or clean one exact active dataset UUID}
        {--confirm : Explicitly request a write operation; an exact typed phrase is still required}
        {--check-official-readiness : Report whether synthetic demo data has been fully removed}
        {--preflight-existing : Read aggregate task and mood counts for the reserved synthetic accounts}';

    protected $description = 'Preview, create, clean, or check readiness for the fixed SPS synthetic demo dataset';

    public function handle(SyntheticDemoDatasetGenerator $generator): int
    {
        try {
            if ($this->option('preflight-existing')) {
                return $this->report($generator->existingActivityPreflight());
            }

            if ($this->option('check-official-readiness')) {
                $confirmed = false;
                if ($this->option('confirm')) {
                    $this->requireConfirmation(
                        'CONFIRM ALL SYNTHETIC RECORDS AND DEMO ACCOUNTS CLEARED',
                        'This is a read-only transition check. It will not change Demo Mode or database records.'
                    );
                    $confirmed = true;
                }
                $readiness = $generator->officialReadiness();
                $readiness['confirmation_received'] = $confirmed;
                $readiness['may_disable_demo_mode'] = $readiness['status'] === 'ready-for-separate-review' && $confirmed;

                return $this->report($readiness);
            }

            $cleanupId = $this->option('cleanup');
            if (is_string($cleanupId) && $cleanupId !== '') {
                if (! $this->option('apply')) {
                    return $this->report($generator->cleanupPreview($cleanupId));
                }

                $this->requireConfirmation('CLEAN SPS SYNTHETIC DATASET '.$cleanupId, 'This deletes only the exact records in this dataset manifest.');
                return $this->report($generator->cleanup($cleanupId));
            }

            if (! $this->option('apply')) {
                return $this->report($generator->preview());
            }

            $this->requireConfirmation('APPLY SPS SIX-MONTH SYNTHETIC DATASET V1', 'This writes only the fixed synthetic dataset and its manifest.');
            return $this->report($generator->apply());
        } catch (Throwable $exception) {
            // Exception text may contain database or runtime details; keep CLI output sanitized.
            $this->error('DEMO DATA operation refused or failed safely. No credentials or exception details are shown.');

            return self::FAILURE;
        }
    }

    private function requireConfirmation(string $phrase, string $purpose): void
    {
        if (! config('demo_mode.enabled') || ! $this->option('confirm') || $this->input->isInteractive() === false) {
            throw new \RuntimeException('Interactive Demo Mode confirmation is required.');
        }

        $this->warn('DEMO DATA — SYNTHETIC ONLY. '.$purpose);
        if (! hash_equals($phrase, (string) $this->ask('Type the exact confirmation phrase to continue'))) {
            throw new \RuntimeException('Confirmation did not match.');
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
