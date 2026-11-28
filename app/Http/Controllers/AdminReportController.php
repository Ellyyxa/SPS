<?php

namespace App\Http\Controllers;

use App\Http\Requests\AdminReportRequest;
use App\Services\AdminAggregateReport;
use App\Services\AdminReportWorkbook;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class AdminReportController extends Controller
{
    public function index(AdminReportRequest $request, AdminAggregateReport $reports)
    {
        $report = $reports->build($request->reportFilters());

        return response()->view('admin.reports.index', ['report' => $report] + $reports->options())
            ->header('Cache-Control', 'private, no-store');
    }

    public function print(AdminReportRequest $request, AdminAggregateReport $reports)
    {
        return response()->view('admin.reports.print', ['report' => $reports->build($request->reportFilters())])
            ->header('Cache-Control', 'private, no-store');
    }

    public function excel(AdminReportRequest $request, AdminAggregateReport $reports, AdminReportWorkbook $workbooks)
    {
        $report = $reports->build($request->reportFilters());
        $filename = 'sps-'.$report['filters']['report_type'].'-'.$report['filters']['start_date'].'-to-'.$report['filters']['end_date'].'.xlsx';

        return response()->streamDownload(function () use ($report, $workbooks) {
            $book = $workbooks->build($report);
            try {
                (new Xlsx($book))->save('php://output');
            } finally {
                $book->disconnectWorksheets();
            }
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
