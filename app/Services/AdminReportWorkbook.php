<?php

namespace App\Services;

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class AdminReportWorkbook
{
    public function build(array $report): Spreadsheet
    {
        $book = new Spreadsheet;
        $title = $this->reportTitle($report['title']);
        $book->getProperties()->setCreator('SPS')->setTitle($title);
        $summary = $book->getActiveSheet()->setTitle('Report Summary');
        $this->rows($summary, [
            [$title, 'Value'],
            ['Current student accounts', $report['students']],
            ['Unique check-in participants', $report['participants']],
            ['Period participation (%)', $report['participation_percentage']],
            ['Check-in entries', $report['mood_entries']],
            ['Tasks due in period', $report['tasks']['total']],
            ['Currently completed tasks', $report['tasks']['completed']],
            ['Currently pending tasks', $report['tasks']['pending']],
            ['Current completion (%)', $report['tasks']['completion_percentage']],
        ]);
        $emotionRows = [['Emotion category', 'Check-in entries']];
        foreach ($report['distribution'] as $category => $count) {
            $emotionRows[] = [$category, $count];
        }
        $this->rows($book->createSheet()->setTitle('Emotion Distribution'), $emotionRows);
        $this->rows($book->createSheet()->setTitle('Task Statistics'), [
            ['Current status of tasks due in period', 'Count'],
            ['Completed', $report['tasks']['completed']],
            ['Pending', $report['tasks']['pending']],
            ['Total', $report['tasks']['total']],
            ['Current completion (%)', $report['tasks']['completion_percentage']],
            ['Definition', $report['definitions']['tasks']],
        ]);
        $metadata = [
            ['Report metadata', 'Value'],
            ['Report type', $report['title']],
            ['Start date (inclusive)', $report['filters']['start_date']],
            ['End date (inclusive)', $report['filters']['end_date']],
            ['Programme', $report['filters']['programme'] ?: 'All programmes'],
            ['Course', $report['filters']['course'] !== '' ? $report['filters']['course'] : 'All courses'],
            ['Semester', $report['filters']['semester'] !== '' ? $report['filters']['semester'] : 'All semesters'],
            ['Timezone', $report['timezone']],
            ['Generated at', $report['generated_at']],
        ];
        foreach ($report['definitions'] as $label => $definition) {
            $metadata[] = [ucfirst($label), $definition];
        }
        $metadata[] = ['Withheld values', 'Withheld means the minimum group threshold was not met; it does not mean zero.'];
        $this->rows($book->createSheet()->setTitle('Filters and Report Metadata'), $metadata);
        $book->setActiveSheetIndex(0);

        return $book;
    }

    protected function reportTitle(string $title): string
    {
        return config('demo_mode.enabled') ? 'DEMO DATA — SYNTHETIC ONLY — '.$title : $title;
    }

    protected function rows(Worksheet $sheet, array $rows): void
    {
        foreach ($rows as $row => $values) {
            foreach ($values as $column => $value) {
                $value ??= 'Withheld';
                // Explicit string cells prevent formula injection via course/semester labels.
                $sheet->setCellValueExplicit([$column + 1, $row + 1], $value, is_int($value) || is_float($value) ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING);
            }
        }
        $sheet->getStyle('A1:B1')->getFont()->setBold(true)->getColor()->setARGB('FF5B3197');
        $sheet->getColumnDimension('A')->setWidth(42);
        $sheet->getColumnDimension('B')->setWidth(85);
        $sheet->getStyle('A1:B'.count($rows))->getAlignment()->setWrapText(true);
        $sheet->getStyle('A1:B1')->getFill()->setFillType('solid')->getStartColor()->setARGB('FFEDE9FE');
        $sheet->getStyle('A1:B'.count($rows))->getAlignment()->setVertical('top');
        $sheet->getPageSetup()->setPaperSize(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::PAPERSIZE_A4)
            ->setOrientation(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::ORIENTATION_LANDSCAPE)
            ->setFitToWidth(1)->setFitToHeight(0)->setRowsToRepeatAtTopByStartAndEnd(1, 1)
            ->setPrintArea('A1:B'.count($rows));
        $sheet->getHeaderFooter()->setOddHeader('&C SPS — Kolej Vokasional Kuala Selangor')
            ->setOddFooter('&R Page &P of &N');
        $sheet->freezePane('A2');
    }
}
