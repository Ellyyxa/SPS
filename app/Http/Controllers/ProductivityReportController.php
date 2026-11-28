<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\Task;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ProductivityReportController extends Controller
{
    public function index(Request $request)
    {
        $filters=$request->validate([
            'search'=>['nullable','string','max:255'],
            'programme'=>['nullable','string',Rule::in(array_keys(config('academic.programmes')))],
            'course'=>['nullable','string','max:255'],
            'semester'=>['nullable','string','max:255'],
        ]);
        $cohort=User::where('role','student');
        if (isset($filters['search']) && $filters['search']!=='') {
            $search=$filters['search'];
            $cohort->where(fn($query)=>$query->where('name','like','%'.$search.'%')->orWhere('student_id','like','%'.$search.'%'));
        }
        foreach(['programme','course','semester'] as $field) {
            if (isset($filters[$field]) && $filters[$field]!=='') $cohort->where($field,$filters[$field]);
        }
        $tasks=Task::whereIn('user_id',(clone $cohort)->select('id'));
        $summary=[
            'students'=>(clone $cohort)->count(),
            'tasks'=>(clone $tasks)->count(),
            'completed'=>(clone $tasks)->where('status','Completed')->count(),
            'pending'=>(clone $tasks)->where('status','Pending')->count(),
        ];
        $students=(clone $cohort)->withCount([
            'tasks',
            'tasks as completed_tasks'=>fn($query)=>$query->where('status','Completed'),
            'tasks as pending_tasks'=>fn($query)=>$query->where('status','Pending'),
        ])->withAvg('tasks','priority_score')->orderBy('name')->orderBy('id')->paginate(12)->withQueryString();
        $courses=User::where('role','student')->whereNotNull('course')->where('course','<>','')->distinct()->orderBy('course')->pluck('course');
        $semesters=User::where('role','student')->whereNotNull('semester')->where('semester','<>','')->distinct()->orderBy('semester')->pluck('semester');

        return view('admin.productivity',compact('students','summary','courses','semesters'));
    }
}