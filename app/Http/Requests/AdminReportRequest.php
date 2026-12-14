<?php

namespace App\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class AdminReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->role === 'admin';
    }

    public function rules(): array
    {
        return [
            'report_type' => ['sometimes', 'required', Rule::in(['overall', 'cohort'])],
            'start_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.today('Asia/Kuala_Lumpur')->toDateString()],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.today('Asia/Kuala_Lumpur')->toDateString()],
            'programme' => ['nullable', 'string', Rule::in(array_keys(config('academic.programmes')))],
            // Existing course labels remain queryable in historical report links.
            'course' => ['nullable', 'string', 'max:255'],
            'semester' => ['nullable', 'string', Rule::in(array_keys(config('academic.semesters')))],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $filters = $this->reportFilters();
            $start = CarbonImmutable::parse($filters['start_date'], 'Asia/Kuala_Lumpur');
            $end = CarbonImmutable::parse($filters['end_date'], 'Asia/Kuala_Lumpur');
            if ($end->lt($start) || $end->gt($start->addYearsNoOverflow(5)->subDay())) {
                $validator->errors()->add('end_date', 'Choose an end date on or after the start date, with a maximum range of five years.');
            }
            if ($filters['report_type'] === 'cohort' && ! array_filter(array_intersect_key($filters, array_flip(['programme', 'course', 'semester'])), fn ($value) => $value !== '')) {
                $validator->errors()->add('programme', 'Select at least one programme, course or semester for a cohort report.');
            }
        }];
    }

    // Explicit whitelist: no identity, search, or arbitrary column can enter exports.
    public function reportFilters(): array
    {
        $end = $this->input('end_date') ?: today('Asia/Kuala_Lumpur')->toDateString();

        return [
            'report_type' => $this->input('report_type', 'overall'),
            'start_date' => $this->input('start_date') ?: CarbonImmutable::parse($end, 'Asia/Kuala_Lumpur')->subDays(29)->toDateString(),
            'end_date' => $end,
            'programme' => $this->input('programme') ?? '',
            'course' => $this->input('course') ?? '',
            'semester' => $this->input('semester') ?? '',
        ];
    }
}
