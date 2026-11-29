<?php

use App\Models\Mood;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-03 20:00:00', 'Asia/Kuala_Lumpur'));
    $this->admin = User::factory()->create(['role' => 'admin']);
    $this->student = User::factory()->create(['role' => 'student', 'student_id' => 'PRIVACY-A']);
    $this->other = User::factory()->create(['role' => 'student', 'student_id' => 'PRIVACY-B']);
    $this->privateMood = $this->student->moods()->create([
        'date' => '2026-11-03', 'mood' => 'Happy', 'note' => 'PRIVATE_A_DO_NOT_DISCLOSE',
    ]);
    $this->student->moods()->create([
        'date' => '2025-12-31', 'mood' => 'Neutral', 'note' => 'PRIVATE_OLD_DO_NOT_DISCLOSE',
    ]);
    $this->other->moods()->create([
        'date' => '2026-11-02', 'mood' => 'Sad', 'note' => 'PRIVATE_B_DO_NOT_DISCLOSE',
    ]);
});

afterEach(function () {
    $this->travelBack();
});

test('guests and students cannot access admin mood or student-management displays', function ($page) {
    $url = match ($page) {
        'history' => route('admin.emotions.show', $this->student),
        'student' => route('admin.students.show', $this->student),
        'accounts' => route('admin.students.index'),
        'dashboard' => route('admin.dashboard'),
        default => route('admin.emotions.index'),
    };
    $this->get($url)->assertRedirect(route('login'));
    $this->actingAs($this->student)->get($url)->assertForbidden();
    $this->getJson($url)->assertForbidden();
})->with(['overview', 'history', 'student', 'accounts', 'dashboard']);

test('general admin pages omit notes from SQL results models HTML and serialized data', function ($page) {
    $url = match ($page) {
        'history' => route('admin.emotions.show', $this->student),
        'student' => route('admin.students.show', $this->student),
        'dashboard' => route('admin.dashboard'),
        default => route('admin.emotions.index'),
    };
    $moodQueries = [];
    DB::listen(function ($event) use (&$moodQueries) {
        if (preg_match('/\bfrom\s+["`]?moods["`]?\b/i', $event->sql)) {
            $moodQueries[] = $event->sql;
        }
    });
    $response = $this->actingAs($this->admin)->get($url)->assertOk()
        ->assertDontSee('PRIVATE_A_DO_NOT_DISCLOSE')
        ->assertDontSee('PRIVATE_B_DO_NOT_DISCLOSE')
        ->assertDontSee('PRIVATE_OLD_DO_NOT_DISCLOSE');
    $models = $response->viewData($page === 'dashboard' ? 'recentMoods' : 'moods');
    foreach ($models as $mood) {
        expect(array_key_exists('note', $mood->getAttributes()))->toBeFalse()
            ->and(array_key_exists('note', $mood->toArray()))->toBeFalse();
    }
    expect($moodQueries)->not->toBeEmpty();
    foreach ($moodQueries as $sql) {
        expect(preg_match('/select\s+(?:["`]?moods["`]?\.)?\*\s+from\s+["`]?moods/i', $sql))->toBe(0)
            ->and(preg_match('/["`]note["`]/i', $sql))->toBe(0);
    }
    if ($page === 'overview') {
        expect(array_key_exists('students', $response->original->getData()))->toBeFalse();
    }
    // Every inline chart payload must also exclude notes and their contents.
    $dom = new DOMDocument();
    @$dom->loadHTML($response->getContent());
    foreach ((new DOMXPath($dom))->query('//script[@type="application/json"]') as $script) {
        expect($script->textContent)->not->toContain('PRIVATE_', '"note"');
        json_decode($script->textContent, true, 512, JSON_THROW_ON_ERROR);
    }
    // Privacy filtering must never erase or rewrite stored historical notes.
    expect($this->privateMood->fresh()->note)->toBe('PRIVATE_A_DO_NOT_DISCLOSE')
        ->and(Mood::count())->toBe(3);
})->with(['overview', 'history', 'student', 'dashboard']);

test('aggregate category statistics and existing record filters continue to work', function () {
    $response = $this->actingAs($this->admin)->get(route('admin.emotions.index', [
        'date' => '2026-11-03',
    ]))->assertOk();
    expect($response->viewData('distribution')->all())->toEqual(['Happy' => 1, 'Neutral' => 0, 'Sad' => 0, 'Stress' => 0, 'Angry' => 0])
        ->and($response->viewData('moods')->total())->toBe(1)
        ->and($response->viewData('moods')->first()->id)->toBe($this->privateMood->id);
    $dashboard = $this->get(route('admin.dashboard'))->assertOk();
    expect($dashboard->viewData('todayMoods'))->toBe(1)
        ->and($dashboard->viewData('todayMoodDistribution')->all())->toEqual(['Happy' => 1]);
});

test('individual admin histories remain scoped to the selected student', function () {
    $response = $this->actingAs($this->admin)->get(route('admin.emotions.show', $this->student))->assertOk();
    expect($response->viewData('moods')->pluck('user_id')->unique()->all())->toBe([$this->student->id]);
    expect($response->viewData('distribution')->keys()->all())->toBe(['Happy','Neutral','Sad','Stress','Angry'])
        ->and($response->viewData('distribution')->sum())->toBe(1);
    $this->get(route('admin.emotions.show', $this->admin))->assertNotFound();
});

test('student can still read own notes but never another students notes', function () {
    $this->other->moods()->create(['date' => today('Asia/Kuala_Lumpur'), 'mood' => 'Neutral']);
    $this->actingAs($this->student)->get(route('moods.index'))->assertOk()
        ->assertSee('PRIVATE_A_DO_NOT_DISCLOSE')->assertDontSee('PRIVATE_B_DO_NOT_DISCLOSE');
    $this->actingAs($this->other)->get(route('moods.index'))->assertOk()
        ->assertSee('PRIVATE_B_DO_NOT_DISCLOSE')->assertDontSee('PRIVATE_A_DO_NOT_DISCLOSE');
});

test('admin student account editing remains available without notes', function () {
    $this->actingAs($this->admin)->get(route('admin.students.edit', $this->student))
        ->assertOk()->assertSee($this->student->email)->assertDontSee('PRIVATE_A_DO_NOT_DISCLOSE');
});
