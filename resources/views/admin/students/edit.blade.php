@extends('layouts.admin')

@section('content')

<div class="mb-8">

    <a
        href="{{ route('admin.students.show', $user) }}"
        class="text-sm font-bold text-purple-800"
    >
        ← Student Details
    </a>

    <h1 class="student-page-title mt-4">
        Edit Student
    </h1>

    <p class="mt-2 text-sm text-slate-500">
        Update the student's account and academic information.
    </p>

</div>


<div class="admin-card max-w-3xl p-6">

    @if($errors->any())

        <div class="mb-6 rounded-xl bg-red-50 p-4 text-sm text-red-700">

            <p class="font-bold">
                Please check the information below.
            </p>

            <ul class="mt-2 list-disc pl-5">
                @foreach($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>

        </div>

    @endif


    <form
        method="POST"
        action="{{ route('admin.students.update', $user) }}"
        class="space-y-5"
    >

        @csrf
        @method('PATCH')


        <div>
            <label class="mb-2 block text-sm font-bold text-slate-700">
                Student ID
            </label>

            <input
                type="text"
                name="student_id"
                value="{{ old('student_id', $user->student_id) }}"
                required
                class="w-full rounded-xl border border-slate-200 px-4 py-3 focus:border-purple-500 focus:outline-none focus:ring-2 focus:ring-purple-100"
            >
        </div>


        <div>
            <label class="mb-2 block text-sm font-bold text-slate-700">
                Full Name
            </label>

            <input
                type="text"
                name="name"
                value="{{ old('name', $user->name) }}"
                required
                class="w-full rounded-xl border border-slate-200 px-4 py-3 focus:border-purple-500 focus:outline-none focus:ring-2 focus:ring-purple-100"
            >
        </div>


        <div>
            <label class="mb-2 block text-sm font-bold text-slate-700">
                Email
            </label>

            <input
                type="email"
                name="email"
                value="{{ old('email', $user->email) }}"
                required
                class="w-full rounded-xl border border-slate-200 px-4 py-3 focus:border-purple-500 focus:outline-none focus:ring-2 focus:ring-purple-100"
            >
        </div>

        <div class="grid gap-5 sm:grid-cols-2">
            @foreach([
                'programme' => array_map('strval', array_keys(config('academic.programmes'))),
                'course' => array_map('strval', array_keys(config('academic.courses'))),
                'semester' => array_map('strval', array_keys(config('academic.semesters'))),
            ] as $field => $options)
                @php
                    $existing = (string) $user->getAttribute($field);
                    $submitted = old($field, $user->getAttribute($field));
                    $selected = is_scalar($submitted) ? (string) $submitted : '';
                    $additional = $field === 'programme' ? array_unique([$existing, $selected]) : [$existing];
                @endphp
                <div class="{{ $field === 'programme' ? 'sm:col-span-2' : '' }}">
                    <label for="{{ $field }}" class="mb-2 block text-sm font-bold text-slate-700">{{ ucfirst($field) }}</label>
                    @if(in_array($field, ['programme', 'course', 'semester'], true))
                    <select id="{{ $field }}" name="{{ $field }}" class="w-full rounded-xl border border-slate-200 px-4 py-3 focus:border-purple-500 focus:outline-none focus:ring-2 focus:ring-purple-100">
                        <option value="" @selected($selected === '')>Not provided</option>
                        @foreach($additional as $value)
                            @if($value !== '' && !in_array($value, $options, true))
                                <option value="{{ $value }}" @selected($selected === $value)>{{ trim($value) === '' ? '(blank value)' : $value }} — {{ $value === $existing ? 'Existing value — pending verification' : 'Previously submitted value' }}</option>
                            @endif
                        @endforeach
                        @foreach($options as $value)
                            @php($configField = ['programme' => 'programmes', 'course' => 'courses', 'semester' => 'semesters'][$field])
                            <option value="{{ $value }}" @selected($selected === (string) $value)>{{ config('academic.'.$configField.'.'.$value, $value) }}</option>
                        @endforeach
                    </select>
                    @else
                        <input id="{{ $field }}" name="{{ $field }}" type="text" value="{{ $selected }}" maxlength="255" placeholder="Not provided" class="w-full rounded-xl border border-slate-200 px-4 py-3 focus:border-purple-500 focus:outline-none focus:ring-2 focus:ring-purple-100">
                    @endif
                    @error($field)<p class="mt-2 text-sm font-semibold text-red-600">{{ $message }}</p>@enderror
                </div>
            @endforeach
        </div>
        <p class="text-xs text-slate-500">Existing academic information is preserved unless you choose a different value. Courses or semesters outside the current lists remain available as labeled existing values.</p>


        <div class="flex flex-wrap gap-3 pt-3">

            <button
                type="submit"
                class="admin-button"
            >
                Save Changes
            </button>

            <a
                href="{{ route('admin.students.show', $user) }}"
                class="rounded-xl border border-slate-200 px-5 py-3 text-sm font-bold text-slate-600 hover:bg-slate-50"
            >
                Cancel
            </a>

        </div>

    </form>

</div>

@endsection
