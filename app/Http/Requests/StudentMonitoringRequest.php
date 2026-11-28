<?php

namespace App\Http\Requests;

class StudentMonitoringRequest extends AdminReportRequest
{
    public function rules(): array
    {
        $rules = parent::rules();
        unset($rules['report_type']);

        return $rules + [
            'search' => ['nullable', 'string', 'max:255'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'history_page' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    public function reportFilters(): array
    {
        return array_replace(parent::reportFilters(), [
            'report_type' => 'overall',
            'search' => $this->input('search') ?? '',
        ]);
    }
}
