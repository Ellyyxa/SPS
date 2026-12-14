<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use ErrorException;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Reader\Exception as ReaderException;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use ZipArchive;

class StudentRoster
{
    public const HEADERS = ['student_id', 'name', 'email', 'programme', 'course', 'semester'];

    public const MAX_KIB = 1024;

    public const MAX_ROWS = 250;

    public function inspect(string $path, string $type): array
    {
        $records = $type === 'csv' ? $this->csv($path) : $this->xlsx($path);
        $headers = array_map(fn ($value) => trim((string) $value), $records[1] ?? []);
        if (count($headers) !== count(self::HEADERS) || array_diff(self::HEADERS, $headers)) {
            throw new InvalidArgumentException('Row 1 must contain exactly the six template headers. Extra columns, including role and password, are forbidden.');
        }

        unset($records[1]);
        if ($records === []) {
            throw new InvalidArgumentException('The roster contains no student rows.');
        }

        $rows = [];
        $seen = ['email' => [], 'student_id' => []];

        foreach ($records as $number => $record) {
            $fields = array_combine($headers, array_slice(array_pad($record, count($headers), ''), 0, count($headers)));
            $fields = array_map('trim', $fields);
            $fields['email'] = mb_strtolower($fields['email']);
            $validator = Validator::make($fields, [
                'student_id' => ['required', 'string', 'max:255'],
                'name' => ['required', 'string', 'max:255'],
                'email' => ['required', 'email', 'max:255'],
                'programme' => ['required', Rule::in(array_keys(config('academic.programmes')))],
                'course' => ['required', Rule::in(array_keys(config('academic.courses')))],
                'semester' => ['required', Rule::in(array_keys(config('academic.semesters')))],
            ]);

            $errors = $validator->errors()->all();
            if (count($record) > count($headers)) {
                $errors[] = 'Unexpected extra columns.';
            }
            foreach ($record as $value) {
                if (preg_match('/^[\s\p{Z}\p{Cf}]*[=+\-@]|[\x00-\x1f\x7f]/u', $value)) {
                    $errors[] = 'Formula-like values and control characters are forbidden.';
                    break;
                }
            }

            foreach (array_keys($seen) as $field) {
                if ($fields[$field] !== '' && mb_strlen($fields[$field]) <= 255) {
                    $seen[$field][mb_strtolower($fields[$field])][] = $number;
                }
            }

            $rows[$number] = ['fields' => $fields, 'errors' => $errors, 'duplicate' => false];
        }

        foreach ($seen as $field => $groups) {
            foreach ($groups as $value => $numbers) {
                $exists = User::query()->where($field, (string) $value)
                    ->orWhereRaw('LOWER('.$field.') = ?', [(string) $value])->exists();
                foreach ($numbers as $number) {
                    if (count($numbers) > 1) {
                        $rows[$number]['errors'][] = "Duplicate {$field} in the roster.";
                    }
                    if ($exists) {
                        $rows[$number]['errors'][] = "The {$field} already belongs to an account.";
                    }
                    $rows[$number]['duplicate'] = $rows[$number]['duplicate'] || count($numbers) > 1 || $exists;
                }
            }
        }

        $proposed = array_filter($rows, fn (array $row) => $row['errors'] === []);
        $duplicates = count(array_filter($rows, fn (array $row) => $row['duplicate']));

        return [
            'rows' => $rows,
            'proposed' => array_map(fn (array $row) => $row['fields'], $proposed),
            'total' => count($rows),
            'valid' => count($proposed),
            'invalid' => count($rows) - count($proposed),
            'duplicates' => $duplicates,
        ];
    }

    private function csv(string $path): array
    {
        $contents = file_get_contents($path);
        if (! mb_check_encoding($contents, 'UTF-8') || str_contains($contents, "\0")) {
            throw new InvalidArgumentException('Use a UTF-8 CSV file.');
        }

        $contents = str_starts_with($contents, "\xEF\xBB\xBF") ? substr($contents, 3) : $contents;
        $field = '(?:"(?:[^"]++|"")*+"|[^",\r\n]*+)';
        $pattern = '/\G'.$field.'(?:,'.$field.')*+(?:\r\n|\n|\r|\z)/';
        $records = [];
        $offset = 0;
        $line = 1;

        while ($offset < strlen($contents)) {
            if (! preg_match($pattern, $contents, $match, 0, $offset)) {
                throw new InvalidArgumentException("Malformed CSV at line {$line}.");
            }

            $record = rtrim($match[0], "\r\n");
            if ($line === 1 || trim($record, " ,\t") !== '') {
                $row = array_map(fn ($value) => (string) $value, str_getcsv($record, ',', '"', ''));
                if ($line === 1 || array_filter($row, fn ($value) => trim($value) !== '') !== []) {
                    $records[$line] = $row;
                }
                $this->checkRowCount($records);
            }
            $offset += strlen($match[0]);
            $line += preg_match_all('/\r\n|\r|\n/', $match[0]);
        }

        return $records;
    }

    private function xlsx(string $path): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new InvalidArgumentException('The file is not a readable XLSX workbook.');
        }

        try {
            $size = 0;
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $size += $zip->statIndex($index)['size'];
            }
            if ($zip->numFiles > 100 || $size > 8 * 1024 * 1024 || $zip->locateName('xl/workbook.xml') === false) {
                throw new InvalidArgumentException('The workbook format or expanded size is unsupported.');
            }
        } finally {
            $zip->close();
        }

        try {
            $reader = new Xlsx;
            $reader->setReadDataOnly(true);
            $reader->setReadEmptyCells(false);
            $sheets = $reader->listWorksheetInfo($path);
            if ($sheets === [] || count($sheets) > 10) {
                throw new InvalidArgumentException('The workbook has an unsupported number of worksheets.');
            }
            foreach ($sheets as $sheetInfo) {
                if ($sheetInfo['totalRows'] > 1000 || $sheetInfo['totalColumns'] > 32) {
                    throw new InvalidArgumentException('Keep workbook cells within the first 1,000 rows and 32 columns.');
                }
            }
            $book = $reader->load($path);
        } catch (ReaderException|ErrorException|\ValueError|\TypeError) {
            throw new InvalidArgumentException('The workbook is malformed or has unsupported encoding.');
        }

        try {
            if ($book->getSheetCount() !== count($sheets)) {
                throw new InvalidArgumentException('The workbook worksheet structure is ambiguous.');
            }

            $studentSheets = [];
            foreach ($sheets as $index => $sheetInfo) {
                $name = (string) ($sheetInfo['worksheetName'] ?? '');
                if (mb_strtolower(trim($name)) === 'students') {
                    $studentSheets[] = $index;
                }
            }

            if (count($studentSheets) > 1) {
                throw new InvalidArgumentException('The workbook contains more than one ambiguous Students worksheet.');
            }
            if (count($sheets) > 1 && $studentSheets === []) {
                throw new InvalidArgumentException('A multi-sheet workbook must contain exactly one Students worksheet.');
            }

            // Existing single-sheet roster workbooks remain valid regardless of their sheet title.
            $sheet = $book->getSheet($studentSheets[0] ?? 0);
            $records = [];
            foreach ($sheet->getCellCollection()->getCoordinates() as $address) {
                $cell = $sheet->getCell($address);
                [$column, $row] = Coordinate::indexesFromString($address);
                if ($cell->getDataType() === DataType::TYPE_FORMULA) {
                    throw new InvalidArgumentException("Row {$row} contains a formula. Use plain values.");
                }
                if ($cell->getValue() === null || trim((string) $cell->getValue()) === '') {
                    continue;
                }
                if ($column > count(self::HEADERS)) {
                    throw new InvalidArgumentException("Row {$row} contains unexpected extra columns.");
                }
                $records[$row][$column - 1] = (string) $cell->getValue();
                $this->checkRowCount($records);
            }

            ksort($records);
            foreach ($records as &$record) {
                $record = array_replace(array_fill(0, count(self::HEADERS), ''), $record);
            }

            return $records;
        } finally {
            $book->disconnectWorksheets();
        }
    }

    private function checkRowCount(array $records): void
    {
        if (count($records) > self::MAX_ROWS + 1) {
            throw new InvalidArgumentException('The roster exceeds 250 student rows.');
        }
    }
}
