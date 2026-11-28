<?php

use App\Models\User;
use App\Models\Mood;
use App\Models\GamificationProfile;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-23 12:00:00','Asia/Kuala_Lumpur'));
    $this->admin=User::factory()->create(['role'=>'admin','name'=>'Alpha Administrator']);
    $this->a=User::factory()->create(['role'=>'student','name'=>'Alpha Student','student_id'=>'REPORT-A','programme'=>'SVM','course'=>'Course A','semester'=>'1']);
    $this->b=User::factory()->create(['role'=>'student','name'=>'Beta Student','student_id'=>'REPORT-B','programme'=>'DVM','course'=>'Course A','semester'=>'1']);
    $this->c=User::factory()->create(['role'=>'student','name'=>'Gamma Student','student_id'=>'REPORT-C','programme'=>'SVM','course'=>'Course A','semester'=>'2']);
    $this->d=User::factory()->create(['role'=>'student','name'=>'Alpha Other','student_id'=>'REPORT-D','programme'=>'SVM','course'=>'Course B','semester'=>'1']);
    foreach([[$this->a,2,1],[$this->b,0,2],[$this->c,1,0],[$this->d,1,0],[$this->admin,3,4]] as [$user,$completed,$pending]){
        for($i=0;$i<$completed+$pending;$i++)$user->tasks()->create(['title'=>'Synthetic reporting task','description'=>'Synthetic only','due_date'=>'2026-11-26','priority'=>'Medium','difficulty'=>2,'status'=>$i<$completed?'Completed':'Pending','priority_score'=>70]);
    }
    foreach([[$this->a,'Happy'],[$this->b,'Neutral'],[$this->admin,'Angry']] as [$user,$mood])$user->moods()->create(['date'=>'2026-11-23','mood'=>$mood,'note'=>'PRIVATE_REPORT_NOTE']);
});
afterEach(function () {$this->travelBack();});

test('report and dashboard include only student tasks and moods',function () {
    $response=$this->actingAs($this->admin)->get(route('admin.productivity'))->assertOk();
    expect($response->viewData('summary'))->toBe(['students'=>4,'tasks'=>7,'completed'=>4,'pending'=>3]);
    expect($response->viewData('students')->pluck('id')->all())->not->toContain($this->admin->id);
    $response->assertSee('not historical completion activity');
    $dashboard=$this->get(route('admin.dashboard'))->assertOk();
    expect($dashboard->viewData('totalTasks'))->toBe(7)->and($dashboard->viewData('completedTasks'))->toBe(4)->and($dashboard->viewData('pendingTasks'))->toBe(3)
        ->and($dashboard->viewData('todayMoods'))->toBe(2)->and($dashboard->viewData('todayMoodDistribution')->all())->toEqual(['Happy'=>1,'Neutral'=>1]);
    $overview=$this->get(route('admin.emotions.index'))->assertOk();
    expect($overview->viewData('distribution')->sum())->toBe(2)->and($overview->viewData('overview')['participants'])->toBe(2);
});

test('search and combined cohort filters constrain cards and every report row',function ($filters,$ids,$summary) {
    $expectedIds=array_map(fn($key)=>$this->$key->id,$ids);
    $response=$this->actingAs($this->admin)->get(route('admin.productivity',$filters))->assertOk();
    expect($response->viewData('summary'))->toBe($summary)->and($response->viewData('students')->pluck('id')->sort()->values()->all())->toBe(collect($expectedIds)->sort()->values()->all());
    expect($response->viewData('students')->sum('tasks_count'))->toBe($summary['tasks']);
})->with([
    [['search'=>'Alpha'],['a','d'],['students'=>2,'tasks'=>4,'completed'=>3,'pending'=>1]],
    [['search'=>'REPORT-A','programme'=>'SVM','course'=>'Course A','semester'=>'1'],['a'],['students'=>1,'tasks'=>3,'completed'=>2,'pending'=>1]],
    [['programme'=>'DVM','course'=>'Course A','semester'=>'1'],['b'],['students'=>1,'tasks'=>2,'completed'=>0,'pending'=>2]],
    [['search'=>'no match'],[],['students'=>0,'tasks'=>0,'completed'=>0,'pending'=>0]],
    [['programme'=>'SVM','course'=>'Course A','semester'=>'9'],[],['students'=>0,'tasks'=>0,'completed'=>0,'pending'=>0]],
]);

test('summary covers all filtered students while table pagination stays bounded',function () {
    User::factory()->count(15)->create(['role'=>'student','programme'=>'SVM','course'=>'Page Course','semester'=>'1'])->each(fn($user)=>$user->tasks()->create(['title'=>'Paged task','due_date'=>'2026-11-26','priority'=>'Low','difficulty'=>1,'status'=>'Pending','priority_score'=>30]));
    $response=$this->actingAs($this->admin)->get(route('admin.productivity',['course'=>'Page Course']))->assertOk();
    expect($response->viewData('summary'))->toBe(['students'=>15,'tasks'=>15,'completed'=>0,'pending'=>15]);
    expect($response->viewData('students')->count())->toBe(12)->and($response->viewData('students')->nextPageUrl())->toContain('course=Page%20Course');
});

test('bounded individual history shares range with categorical totals without notes',function () {
    for($day=1;$day<=20;$day++)$this->a->moods()->create(['date'=>sprintf('2026-11-%02d',$day),'mood'=>'Sad','note'=>'PRIVATE_REPORT_NOTE']);
    $this->a->moods()->create(['date'=>'2025-01-01','mood'=>'Angry','note'=>'PRIVATE_OLD_REPORT_NOTE']);
    $response=$this->actingAs($this->admin)->get(route('admin.emotions.show',[$this->a,'start_date'=>'2026-11-01','end_date'=>'2026-11-20']))->assertOk();
    expect($response->viewData('moods')->count())->toBe(15)->and($response->viewData('moods')->total())->toBe(20)
        ->and($response->viewData('distribution')->all())->toBe(['Happy'=>0,'Neutral'=>0,'Sad'=>20,'Stress'=>0,'Angry'=>0]);
    expect($response->viewData('moods')->first()->date->toDateString())->toBe('2026-11-20')
        ->and($response->viewData('moods')->nextPageUrl())->toContain('start_date=2026-11-01','end_date=2026-11-20');
    foreach($response->viewData('moods') as $mood)expect($mood->user_id)->toBe($this->a->id)->and($mood->getAttributes())->not->toHaveKey('note');
    $response->assertDontSee('PRIVATE_REPORT_NOTE')->assertDontSee('PRIVATE_OLD_REPORT_NOTE');
    $default=$this->get(route('admin.emotions.show',$this->a))->assertOk();
    expect($default->viewData('start')->toDateString())->toBe('2026-10-25')->and($default->viewData('distribution')->sum())->toBe(21);
    $old=$this->get(route('admin.emotions.show',[$this->a,'start_date'=>'2025-01-01','end_date'=>'2025-01-01']))->assertOk();
    expect($old->viewData('distribution')['Angry'])->toBe(1);
});

test('individual history empty dates and invalid ranges are safe',function () {
    $response=$this->actingAs($this->admin)->get(route('admin.emotions.show',[$this->a,'start_date'=>'2024-01-01','end_date'=>'2024-01-31']))->assertOk();
    expect($response->viewData('moods')->total())->toBe(0)->and($response->viewData('distribution')->sum())->toBe(0);
    foreach([
        ['start_date'=>'2026-11-20','end_date'=>'2026-11-01'],
        ['start_date'=>'2020-01-01','end_date'=>'2026-11-23'],
        ['end_date'=>'2026-11-24'],['start_date'=>'invalid'],['start_date'=>['invalid']],
    ] as $filters)$this->get(route('admin.emotions.show',[$this->a]+$filters))->assertRedirect()->assertSessionHasErrors();
});

test('all admin reporting displays execute no write SQL or gamification mutation',function () {
    GamificationProfile::create(['user_id'=>$this->a->id,'total_xp'=>500,'current_streak'=>3,'longest_streak'=>5,'last_qualifying_activity_date'=>'2026-10-01']);
    $before=GamificationProfile::first()->getAttributes();$writes=[];$moodQueries=[];
    DB::listen(function($query) use (&$writes,&$moodQueries){
        if(preg_match('/^\s*(insert|update|delete|replace|create|alter|drop|truncate)\b/i',$query->sql))$writes[]=$query->sql;
        if(preg_match('/\bfrom\s+["`]?moods["`]?\b/i',$query->sql))$moodQueries[]=$query->sql;
    });
    foreach([
        route('admin.productivity',['search'=>'Alpha']),route('admin.dashboard'),route('admin.emotions.index'),route('admin.emotions.show',$this->a),route('admin.students.show',$this->a),
    ] as $url)$this->actingAs($this->admin)->get($url)->assertOk()->assertDontSee('PRIVATE_REPORT_NOTE');
    expect($writes)->toBe([])->and(GamificationProfile::first()->getAttributes())->toBe($before);
    $this->assertDatabaseCount('gamification_profiles',1);$this->assertDatabaseCount('xp_transactions',0);$this->assertDatabaseCount('gamification_streak_days',0);$this->assertDatabaseCount('user_achievements',0);
    foreach($moodQueries as $sql)expect($sql)->not->toMatch('/select\s+(?:["`]?moods["`]?\.)?\*\s+from\s+["`]?moods\b/i')->not->toMatch('/["`]note["`]/i');
});

test('report validation and authorization remain enforced',function () {
    $this->get(route('admin.productivity'))->assertRedirect(route('login'));
    $this->actingAs($this->a)->get(route('admin.productivity'))->assertForbidden();
    $this->get(route('admin.emotions.show',$this->b))->assertForbidden();
    $this->actingAs($this->admin)->get(route('admin.emotions.show',$this->admin))->assertNotFound();
    foreach([['programme'=>'other'],['search'=>['invalid']],['semester'=>['invalid']]] as $filters)$this->get(route('admin.productivity',$filters))->assertRedirect()->assertSessionHasErrors();
});
test('administrator-only records produce zero student monitoring totals',function () {
    User::where('role','student')->delete(); // Guarded SQLite test records only.
    $report=$this->actingAs($this->admin)->get(route('admin.productivity'))->assertOk();
    expect($report->viewData('summary'))->toBe(['students'=>0,'tasks'=>0,'completed'=>0,'pending'=>0]);
    expect($report->viewData('students')->total())->toBe(0);
    $dashboard=$this->get(route('admin.dashboard'))->assertOk();
    expect($dashboard->viewData('totalStudents'))->toBe(0)->and($dashboard->viewData('totalTasks'))->toBe(0)
        ->and($dashboard->viewData('todayMoods'))->toBe(0)->and($dashboard->viewData('todayMoodDistribution')->all())->toBe([]);
});
