<?php

namespace App\Console\Commands;

use App\Http\Controllers\AdminStudentImportController;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\UnableToRetrieveMetadata;

class PurgeStudentRosterPreviews extends Command
{
    protected $signature = 'sps:purge-student-roster-previews';

    protected $description = 'Remove expired private student roster uploads';

    public function handle(): int
    {
        $disk = Storage::disk('local');
        $cutoff = now()->timestamp - AdminStudentImportController::LIFETIME;
        $failed = false;

        foreach ($disk->files(AdminStudentImportController::DIRECTORY) as $file) {
            try {
                if ($disk->lastModified($file) <= $cutoff && ! $disk->delete($file)) {
                    $failed = true;
                }
            } catch (UnableToRetrieveMetadata) {
                $failed = $disk->exists($file) || $failed;
            }
        }

        if ($failed) {
            $this->error('Some expired roster uploads could not be removed.');
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
