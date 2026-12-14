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
                $book->getProperties()
                    ->setCreator('SPS')
                    ->setTitle('SPS Student Roster Import Template')
                    ->setSubject('Instructions and validated student roster template');

                $purple = 'FF5B3197';
                $white = 'FFFFFFFF';
                $instructions = $book->getActiveSheet();
                $instructions->setTitle('Instructions');
                $instructions->getTabColor()->setRGB('5B3197');
                $instructions->mergeCells('A1:F1');
                $instructions->setCellValue('A1', 'SPS | Student Roster Import');
                $instructions->getStyle('A1:F1')->applyFromArray([
                    'font' => ['name' => 'Aptos Display', 'size' => 20, 'bold' => true, 'color' => ['argb' => $white]],
                    'fill' => ['fillType' => 'solid', 'startColor' => ['argb' => $purple]],
                    'alignment' => ['vertical' => 'center'],
                ]);
                $instructions->getRowDimension(1)->setRowHeight(38);
                $instructions->mergeCells('A2:F2');
                $instructions->setCellValue('A2', 'Prepare a student roster for Admin review. No account is created until an authorized Admin reviews and confirms the private preview.');
                $instructions->getStyle('A2:F2')->getAlignment()->setWrapText(true)->setVertical('center');
                $instructions->getRowDimension(2)->setRowHeight(34);

                $instructionRows = [
                    4 => ['Before you begin', 'Complete the Students worksheet only. Keep its six column headers unchanged and enter one student per row.'],
                    5 => ['Required fields', 'All six fields are required. Their purple headers have a red underline. Do not add password, role, class, cohort, or other columns.'],
                    6 => ['student_id', 'Enter the institution-issued student ID. The import worksheet formats this column as text to preserve leading zeroes.'],
                    7 => ['name', 'Enter the student name supplied by the institution.'],
                    8 => ['email', 'Enter a valid individual student email address. Duplicate email addresses are rejected.'],
                    9 => ['programme', 'Choose SVM or DVM.'],
                    10 => ['course', 'Choose BAK, KPD, BPM, OPP, KMK, HBP, or HSK.'],
                    11 => ['semester', 'Choose 1, 2, 3, or 4.'],
                    13 => ['Duplicate checks', 'Student IDs and email addresses must be unique in this file and must not already belong to an SPS account. Existing accounts are never replaced or updated.'],
                    14 => ['Privacy', 'Treat roster files as confidential. Review all validation results before confirmation and remove local copies according to college policy.'],
                    16 => ['Workbook use', 'Do not rename or remove the Students worksheet. SPS reads roster rows only from that worksheet. Existing single-sheet XLSX rosters remain supported.'],
                ];
                foreach ($instructionRows as $row => [$heading, $description]) {
                    $instructions->setCellValue("A{$row}", $heading);
                    $instructions->mergeCells("B{$row}:F{$row}");
                    $instructions->setCellValue("B{$row}", $description);
                    $instructions->getStyle("A{$row}:F{$row}")->getAlignment()->setWrapText(true)->setVertical('top');
                    $instructions->getRowDimension($row)->setRowHeight(in_array($row, [4, 13, 14, 16], true) ? 42 : 30);
                }
                $instructions->getStyle('A4:A16')->getFont()->setBold(true)->getColor()->setARGB($purple);
                $instructions->getStyle('A4:F16')->getBorders()->getBottom()
                    ->setBorderStyle(\PhpOffice\PhpSpreadsheet\Style\Border::BORDER_HAIR)
                    ->getColor()->setARGB('FFD8CFF0');
                $instructions->getColumnDimension('A')->setWidth(25);
                foreach (['B', 'C', 'D', 'E', 'F'] as $column) {
                    $instructions->getColumnDimension($column)->setWidth(17);
                }
                $instructions->freezePane('A4');

                $sheet = $book->createSheet();
                $sheet->setTitle('Students');
                $sheet->getTabColor()->setRGB('5B3197');
                $sheet->fromArray(StudentRoster::HEADERS, null, 'A1');
                $sheet->getStyle('A1:F1')->applyFromArray([
                    'font' => ['name' => 'Aptos', 'size' => 11, 'bold' => true, 'color' => ['argb' => $white]],
                    'fill' => ['fillType' => 'solid', 'startColor' => ['argb' => $purple]],
                    'alignment' => ['horizontal' => 'center', 'vertical' => 'center', 'wrapText' => true],
                    'borders' => ['bottom' => ['borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_MEDIUM, 'color' => ['argb' => 'FFDC2626']]],
                ]);
                $sheet->getRowDimension(1)->setRowHeight(30);
                $sheet->freezePane('A2');
                $sheet->setAutoFilter('A1:F'.(StudentRoster::MAX_ROWS + 1));

                foreach (['A' => 22, 'B' => 30, 'C' => 34, 'D' => 18, 'E' => 18, 'F' => 14] as $column => $width) {
                    $sheet->getColumnDimension($column)->setWidth($width);
                    $sheet->getStyle($column.'2:'.$column.(StudentRoster::MAX_ROWS + 1))
                        ->getNumberFormat()->setFormatCode(\PhpOffice\PhpSpreadsheet\Style\NumberFormat::FORMAT_TEXT);
                }
                foreach (StudentRoster::HEADERS as $index => $header) {
                    $column = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($index + 1);
                    $sheet->getComment($column.'1')->getText()->createTextRun(ucwords(str_replace('_', ' ', $header)).' is required.');
                }

                foreach ([
                    'D' => ['SVM', 'DVM'],
                    'E' => ['BAK', 'KPD', 'BPM', 'OPP', 'KMK', 'HBP', 'HSK'],
                    'F' => ['1', '2', '3', '4'],
                ] as $column => $values) {
                    $validation = new \PhpOffice\PhpSpreadsheet\Cell\DataValidation;
                    $validation->setType(\PhpOffice\PhpSpreadsheet\Cell\DataValidation::TYPE_LIST);
                    $validation->setErrorStyle(\PhpOffice\PhpSpreadsheet\Cell\DataValidation::STYLE_STOP);
                    $validation->setAllowBlank(false);
                    $validation->setShowInputMessage(true);
                    $validation->setShowErrorMessage(true);
                    $validation->setPromptTitle('Required approved value');
                    $validation->setPrompt('Select one of the listed values. This field is required.');
                    $validation->setErrorTitle('Value not allowed');
                    $validation->setError('Choose one of the approved values shown in the dropdown.');
                    $validation->setFormula1('"'.implode(',', $values).'"');
                    $sheet->setDataValidation($column.'2:'.$column.(StudentRoster::MAX_ROWS + 1), $validation);
                }

                $book->setActiveSheetIndex(0);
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
