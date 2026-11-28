<?php

namespace App\Http\Controllers;

use App\Http\Requests\StudentMonitoringRequest;
use App\Services\AdminAggregateReport;
use App\Services\IndividualReportWorkbook;
use App\Services\StudentMonitoringReport;
use Illuminate\Support\Facades\Gate;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class StudentMonitoringController extends Controller
{
    public function index(StudentMonitoringRequest $request, StudentMonitoringReport $reports, AdminAggregateReport $options)
    {
        Gate::authorize('preview-student-monitoring');
        $filters = $request->reportFilters();

        return response()->view('admin.reports.monitoring', [
            'students' => $reports->students($filters), 'filters' => $filters,
        ] + $options->options())->header('Cache-Control', 'private, no-store')->header('X-Robots-Tag', 'noindex, nofollow');
    }

    public function show(StudentMonitoringRequest $request, string $student, StudentMonitoringReport $reports)
    {
        return response()->view('admin.reports.individual', [
            'report' => $reports->build($student, $request->reportFilters()),
        ])->header('Cache-Control', 'private, no-store')->header('X-Robots-Tag', 'noindex, nofollow');
    }

    public function print(StudentMonitoringRequest $request, string $student, StudentMonitoringReport $reports)
    {
        $report = $reports->build($student, $request->reportFilters(), true);

        return response()->view('admin.reports.print', [
            'report' => $report,
            'reportBody' => 'admin.reports.partials.individual',
            'previewUrl' => route('admin.reports.students.show', ['student' => $student] + $report['filters']),
        ])->header('Cache-Control', 'private, no-store')->header('X-Robots-Tag', 'noindex, nofollow');
    }

    public function excel(StudentMonitoringRequest $request, string $student, StudentMonitoringReport $reports, IndividualReportWorkbook $workbooks)
    {
        $report = $reports->build($student, $request->reportFilters(), true);
        return response()->streamDownload(function () use ($report, $workbooks) {
            $book = $workbooks->build($report);
            try {
                (new Xlsx($book))->save('php://output');
            } finally {
                $book->disconnectWorksheets();
            }
        }, 'sps-individual-'.$report['filters']['start_date'].'-to-'.$report['filters']['end_date'].'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
