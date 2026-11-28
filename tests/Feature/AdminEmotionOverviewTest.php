<?php

use App\Models\User;
use Carbon\Carbon;

beforeEach(function () {
    // UTC is still the previous day at this Malaysian instant.
    $this->travelTo(Carbon::parse('2026-11-03 00:15:00', 'Asia/Kuala_Lumpur'));
    $this->admin = User::factory()->create(['role' => 'admin']);
    $this->a = User::factory()->create(['role' => 'student', 'programme' => 'SVM', 'course' => 'Computing', 'semester' => '1']);
    $this->b = User::factory()->create(['role' => 'student', 'programme' => 'SVM', 'course' => 'Computing', 'semester' => '2']);
    $this->c = User::factory()->create(['role' => 'student', 'programme' => 'DVM', 'course' => 'Business', 'semester' => '1']);
    $this->a->moods()->create(['date' => '2026-11-03', 'mood' => 'Happy', 'note' => 'SECRET_OVERVIEW_NOTE']);
    $this->a->moods()->create(['date' => '2026-11-02', 'mood' => 'Sad']);
    $this->b->moods()->create(['date' => '2026-11-02', 'mood' => 'Neutral']);
    $this->c->moods()->create(['date' => '2026-11-03', 'mood' => 'Stress']);
    $this->admin->moods()->create(['date' => '2026-11-03', 'mood' => 'Angry']);
});

afterEach(function () { $this->travelBack(); });

test('overview counts current student accounts and unique participants using Malaysian today', function () {
    $response = $this->actingAs($this->admin)->get(route('admin.emotions.index'))->assertOk()
        ->assertDontSee('SECRET_OVERVIEW_NOTE')->assertSee('Asia/Kuala_Lumpur');
    expect($response->viewData('selectedDate'))->toBe('2026-11-03')
        ->and($response->viewData('overview'))->toEqual(['total' => 3, 'participants' => 2, 'missing' => 1, 'percentage' => 66.7])
        ->and($response->viewData('distribution')->all())->toEqual(['Happy' => 1, 'Neutral' => 0, 'Sad' => 0, 'Stress' => 1, 'Angry' => 0])
        ->and($response->viewData('moods')->total())->toBe(2);
    foreach ($response->viewData('moods') as $mood) {
        expect($mood->getAttributes())->not->toHaveKey('note');
    }
});

test('combined cohort filters consistently constrain cards chart and history', function () {
    $response = $this->actingAs($this->admin)->get(route('admin.emotions.index', [
        'programme' => 'SVM', 'course' => 'Computing', 'semester' => '1', 'date' => '2026-11-02',
    ]))->assertOk();
    expect($response->viewData('overview'))->toEqual(['total' => 1, 'participants' => 1, 'missing' => 0, 'percentage' => 100])
        ->and($response->viewData('distribution')->all())->toEqual(['Happy' => 0, 'Neutral' => 0, 'Sad' => 1, 'Stress' => 0, 'Angry' => 0])
        ->and($response->viewData('moods')->total())->toBe(1)
        ->and($response->viewData('moods')->first()->user_id)->toBe($this->a->id)
        ->and($response->viewData('moods')->first()->date->toDateString())->toBe('2026-11-02');
});

test('zero students and zero entries are safe', function ($filters, $total) {
    $response = $this->actingAs($this->admin)->get(route('admin.emotions.index', $filters))->assertOk();
    expect($response->viewData('overview'))->toEqual(['total' => $total, 'participants' => 0, 'missing' => $total, 'percentage' => 0])
        ->and($response->viewData('distribution')->sum())->toBe(0)
        ->and($response->viewData('moods')->total())->toBe(0);
})->with([
    'empty cohort' => [['course' => 'No such course'], 0],
    'empty date' => [['date' => '2024-01-01'], 3],
]);

test('invalid filters are rejected', function ($filters, $field) {
    $this->actingAs($this->admin)->get(route('admin.emotions.index', $filters))
        ->assertRedirect()->assertSessionHasErrors($field);
})->with([
    [['date' => 'not-a-date'], 'date'],
    [['date' => '2026-11-04'], 'date'],
    [['programme' => 'INVALID'], 'programme'],
    [['course' => ['Computing']], 'course'],
]);

test('overview history is paginated and retains cohort filters', function () {
    User::factory()->count(17)->create(['role' => 'student', 'programme' => 'DVM', 'course' => 'Business', 'semester' => '1'])
        ->each(fn ($student) => $student->moods()->create(['date' => '2026-11-03', 'mood' => 'Neutral']));
    $response = $this->actingAs($this->admin)->get(route('admin.emotions.index', ['programme' => 'DVM']))->assertOk();
    expect($response->viewData('moods')->count())->toBe(15)
        ->and($response->viewData('moods')->total())->toBe(18)
        ->and($response->viewData('moods')->nextPageUrl())->toContain('programme=DVM')
        ->and($response->viewData('overview')['participants'])->toBe(18);
});
