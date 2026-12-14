<?php

namespace App\Services;

use Illuminate\Support\Facades\Gate;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;

class IndividualReportWorkbook extends AdminReportWorkbook
{
    public function build(array $report): Spreadsheet
    {
        Gate::authorize(StudentMonitoringReport::EXPORT_GATE, (string) $report['student']['id']);
        $book = new Spreadsheet;
        $title = $this->reportTitle($report['title']);
        $book->getProperties()->setCreator('SPS')->setTitle($title);
        $student = $report['student'];
        $summary = $book->getActiveSheet()->setTitle('Student Summary');
        $this->rows($summary, [
            [$title, 'Value'],
            ['College', $report['college']],
            ['Student name', $student['name']],
            ['Student ID', $student['student_id'] ?? 'Not recorded'],
            ['Programme', $student['programme'] ?? 'Not recorded'],
            ['Course', $student['course'] ?? 'Not recorded'],
            ['Semester', $student['semester'] ?? 'Not recorded'],
            ['Period start (inclusive)', Date::stringToExcel($report['filters']['start_date'])],
            ['Period end (inclusive)', Date::stringToExcel($report['filters']['end_date'])],
            ['Recorded check-in days', $report['check_ins']],
            ['Selected calendar days', $report['calendar_days']],
            ['Recorded participation', $report['participation_percentage'] / 100],
            ['Generated at', $report['generated_at']],
            ['Timezone', $report['timezone']],
            ['Participation definition', $report['definitions']['participation']],
            ['Privacy', $report['definitions']['privacy']],
        ]);
        $summary->getStyle('B8:B9')->getNumberFormat()->setFormatCode('dd mmm yyyy');
        $summary->getStyle('B12')->getNumberFormat()->setFormatCode('0.0%');
        $history = [['Represented date (Malaysia)', 'Emotion category']];
        foreach ($report['history'] as $mood) {
            $history[] = [Date::stringToExcel($mood->date->toDateString()), $mood->mood];
        }
        $historySheet = $book->createSheet()->setTitle('Emotion History');
        $this->rows($historySheet, $history);
        if (count($history) > 1) {
            $historySheet->getStyle('A2:A'.count($history))->getNumberFormat()->setFormatCode('dd mmm yyyy');
        }
        $distribution = [['Emotion category', 'Check-in entries']];
        foreach ($report['distribution'] as $mood => $count) {
            $distribution[] = [$mood, $count];
        }
        $this->rows($book->createSheet()->setTitle('Emotion Distribution'), $distribution);
        $taskSheet = $book->createSheet()->setTitle('Task Statistics');
        $this->rows($taskSheet, [
            ['Current status of tasks due in period', 'Value'],
            ['Total', $report['tasks']['total']],
            ['Completed', $report['tasks']['completed']],
            ['Pending', $report['tasks']['pending']],
            ['Current completion', $report['tasks']['completion_percentage'] / 100],
            ['Definition', $report['definitions']['tasks']],
        ]);
        $taskSheet->getStyle('B5')->getNumberFormat()->setFormatCode('0.0%');
        foreach ($book->getAllSheets() as $sheet) {
            $sheet->setShowGridlines(false);
            $sheet->getStyle('A1:B1')->getFill()->setFillType('solid')->getStartColor()->setARGB('FFEDE9FE');
            $sheet->getColumnDimension('A')->setWidth(40);
            $sheet->getColumnDimension('B')->setWidth(72);
            $sheet->getPageSetup()->setPaperSize(PageSetup::PAPERSIZE_A4)->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)
                ->setFitToWidth(1)->setFitToHeight(0)->setRowsToRepeatAtTopByStartAndEnd(1, 1)
                ->setPrintArea('A1:B'.$sheet->getHighestRow());
            $sheet->getHeaderFooter()->setOddHeader('&C SPS — Kolej Vokasional Kuala Selangor')
                ->setOddFooter('&L Restricted student report &R Page &P of &N');
        }
        $book->setActiveSheetIndex(0);
        return $book;
    }
}
