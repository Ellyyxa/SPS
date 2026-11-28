<?php

namespace App\Http\Controllers;

use App\Services\StudentAccountImport;
use App\Services\StudentActivation;
use App\Services\StudentRoster;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

class AdminStudentImportController extends Controller
{
    public const DIRECTORY = 'student-roster-previews';

    public const LIFETIME = 600;

    private const SESSION_KEY = 'student_roster_preview';

    public function index()
    {
        return $this->page();
    }

    public function template()
    {
        return $this->download('student-roster-template.csv', function ($stream) {
            fputcsv($stream, StudentRoster::HEADERS, ',', '"', '');
        });
    }

    public function excelTemplate()
    {
        return response()->streamDownload(function () {
            $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet;
            try {
                $sheet = $book->getActiveSheet();
                $sheet->fromArray(StudentRoster::HEADERS);
                $sheet->getStyle('A:A')->getNumberFormat()
                    ->setFormatCode(\PhpOffice\PhpSpreadsheet\Style\NumberFormat::FORMAT_TEXT);
                (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save('php://output');
            } finally {
                $book->disconnectWorksheets();
            }
        }, 'student-roster-template.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function preview(Request $request, StudentRoster $roster)
    {
        $request->validate(['roster' => ['required', 'file', 'max:'.StudentRoster::MAX_KIB]]);
        $file = $request->file('roster');
        $type = strtolower($file->getClientOriginalExtension());
        if (! in_array($type, ['csv', 'xlsx'], true)) {
            return $this->page(error: 'Choose a CSV or XLSX file.', status: 422);
        }

        $token = bin2hex(random_bytes(32));
        $path = self::DIRECTORY.'/'.$token;
        $disk = $this->disk();
        if (! $disk->putFileAs(self::DIRECTORY, $file, $token, 'private')) {
            return $this->page(error: 'The roster could not be stored. Try again.', status: 503);
        }

        $keep = false;
        try {
            $hash = hash_file('sha256', $disk->path($path));
            if ($hash === false) {
                return $this->page(error: 'The roster could not be read. Try again.', status: 503);
            }
            $preview = $roster->inspect($disk->path($path), $type);
            $this->discard($request);
            $request->session()->put(self::SESSION_KEY, [
                'admin' => $request->user()->getAuthIdentifier(),
                'token' => $token,
                'type' => $type,
                'hash' => $hash,
                'fingerprint' => $this->fingerprint($preview),
                'expires' => now()->timestamp + self::LIFETIME,
            ]);
            $keep = true;

            return $this->page($preview, $token);
        } catch (InvalidArgumentException $exception) {
            return $this->page(error: $exception->getMessage(), status: 422);
        } finally {
            if (! $keep) {
                $disk->delete($path);
            }
        }
    }

    public function confirm(Request $request, StudentRoster $roster, StudentAccountImport $writer, StudentActivation $activation)
    {
        $request->validate(['reviewed' => ['accepted']]);
        $preview = $this->revalidate($request, $roster);
        abort_unless($this->creationEnabled(), 503, 'Account creation is disabled for this deployment.');
        abort_if($preview['proposed'] === [], 422, 'The roster has no eligible student accounts.');

        try {
            $created = $writer->create($preview['proposed']);
        } catch (UniqueConstraintViolationException) {
            $this->discard($request);
            abort(409, 'An account was created after review. Upload the roster again to check for duplicates.');
        }

        $this->discard($request);
        $studentIds = array_column($preview['proposed'], 'student_id');
        $failed = [];
        foreach ($created as $index => $studentId) {
            if (! $activation->invite($studentId)) {
                $failed[$studentId] = $studentIds[$index];
            }
        }

        return $this->page($preview, result: [
            'created' => count($created),
            'accepted' => count($created) - count($failed),
            'failed' => $failed,
        ]);
    }

    public function errors(Request $request, StudentRoster $roster)
    {
        $preview = $this->revalidate($request, $roster);

        return $this->download('student-roster-errors.csv', function ($stream) use ($preview) {
            fputcsv($stream, ['row', 'message'], ',', '"', '');
            foreach ($preview['rows'] as $number => $row) {
                foreach ($row['errors'] as $message) {
                    // Never export roster values. Prefix diagnostic text as a spreadsheet literal.
                    fputcsv($stream, [$number, "'".$message], ',', '"', '');
                }
            }
        });
    }

    private function revalidate(Request $request, StudentRoster $roster): array
    {
        $token = $request->input('preview_token');
        $pending = $request->session()->get(self::SESSION_KEY);

        abort_unless(is_string($token) && $pending
            && $pending['admin'] === $request->user()->getAuthIdentifier()
            && hash_equals($pending['token'], $token), 403, 'This preview does not belong to your session.');

        $path = $this->disk()->path(self::DIRECTORY.'/'.$pending['token']);
        if ($pending['expires'] <= now()->timestamp || ! is_file($path)) {
            $this->discard($request);
            abort(410, 'The preview expired. Upload the roster again.');
        }

        try {
            $hash = hash_file('sha256', $path);
            if ($hash === false || ! hash_equals($pending['hash'], $hash)) {
                throw new InvalidArgumentException;
            }
            $preview = $roster->inspect($path, $pending['type']);
            $hash = hash_file('sha256', $path);
            if ($hash === false || ! hash_equals($pending['hash'], $hash)
                || ! hash_equals($pending['fingerprint'], $this->fingerprint($preview))) {
                throw new InvalidArgumentException;
            }
        } catch (InvalidArgumentException) {
            $this->discard($request);
            abort(409, 'The roster or its validation results changed. Upload it again to review the current results.');
        }

        return $preview;
    }

    private function discard(Request $request): void
    {
        $pending = $request->session()->pull(self::SESSION_KEY);
        if (is_array($pending)) {
            $this->disk()->delete(self::DIRECTORY.'/'.$pending['token']);
        }
    }

    private function disk(): FilesystemAdapter
    {
        return Storage::disk('local');
    }

    private function fingerprint(array $preview): string
    {
        return hash('sha256', serialize($preview));
    }

    private function creationEnabled(): bool
    {
        return config('student_onboarding.import_enabled') === true
            && app(StudentActivation::class)->invitationMailer() !== null;
    }

    private function page(?array $preview = null, ?string $token = null, ?string $error = null, ?array $result = null, int $status = 200)
    {
        $creationEnabled = $this->creationEnabled();

        return response()->view('admin.students.import', compact('preview', 'token', 'error', 'result', 'creationEnabled'), $status)
            ->header('Cache-Control', 'private, no-store');
    }

    private function download(string $filename, callable $write)
    {
        return response()->streamDownload(function () use ($write) {
            $stream = fopen('php://output', 'wb');
            $write($stream);
            fclose($stream);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }
}
