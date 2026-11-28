@extends('layouts.admin')
@section('content')
<a href="{{ route('admin.emotions.index') }}" class="text-sm font-bold text-purple-800">← Emotion Analysis</a>
<h1 class="student-page-title mt-3">{{ $user->name }}’s emotions</h1>
<p class="mt-2 text-sm text-slate-600">{{ $start->format('d M Y') }} – {{ $end->format('d M Y') }} · Malaysia calendar dates. Check-ins are optional; missing records are not evidence of distress.</p>
<form method="GET" action="{{ route('admin.emotions.show',$user) }}" class="admin-card mt-6 grid gap-4 p-5 sm:grid-cols-3">
<label class="text-sm font-bold">Start date<input type="date" name="start_date" value="{{ old('start_date', $start->toDateString()) }}" max="{{ today('Asia/Kuala_Lumpur')->toDateString() }}" class="admin-input mt-2 w-full"></label>
<label class="text-sm font-bold">End date<input type="date" name="end_date" value="{{ old('end_date', $end->toDateString()) }}" max="{{ today('Asia/Kuala_Lumpur')->toDateString() }}" class="admin-input mt-2 w-full"><span class="block mt-1 text-xs font-normal">Maximum five years.</span></label>
<div class="flex flex-wrap items-end gap-2"><button class="admin-button">Apply dates</button><a class="admin-button-secondary" href="{{ route('admin.emotions.show',$user) }}">Last 30 days</a></div>
@if($errors->any())<div class="text-sm text-red-700 sm:col-span-3" role="alert">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
</form>
<section class="admin-card mt-6 p-5"><h2 class="font-extrabold">Mood-category counts in selected period</h2>
<p class="mt-1 text-sm text-slate-600">All matching entries in this date range. Categories are not diagnoses or numeric wellbeing scores.</p>
<div class="grid gap-5 md:grid-cols-2"><canvas class="admin-chart" data-admin-chart="#student-emotion-distribution" role="img" aria-label="Mood-category counts" aria-describedby="student-emotion-summary"></canvas>
<div id="student-emotion-summary" class="self-center">@foreach($distribution as $category=>$count)<p class="flex justify-between gap-4 border-b py-2"><span>{{ $category }}</span><strong>{{ $count }}</strong></p>@endforeach</div></div></section>
<section class="admin-card mt-6 overflow-hidden"><div class="border-b p-4 font-extrabold">Mood history · {{ $moods->total() }} matching entries</div>
@forelse($moods as $mood)<div class="flex justify-between border-b p-4"><span><strong>{{ $mood->mood }}</strong></span><small>{{ $mood->date->format('d M Y') }}</small></div>@empty<p class="p-5">No mood entries in this date range.</p>@endforelse
<div class="p-5">{{ $moods->links() }}</div></section>
<script id="student-emotion-distribution" type="application/json">@json($distribution)</script>
@endsection