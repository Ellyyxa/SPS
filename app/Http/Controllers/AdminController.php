<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\Task;
use App\Models\Mood;
use App\Models\Notification;

class AdminController extends Controller
{
    public function dashboard()
    {
        $totalStudents = User::where('role', 'student')->count();

        $studentTasks=Task::whereHas('user',fn($query)=>$query->where('role','student'));
        $studentMoods=Mood::whereHas('user',fn($query)=>$query->where('role','student'));
        $totalTasks = (clone $studentTasks)->count();

        $completedTasks = (clone $studentTasks)->where('status', 'Completed')->count();

        $pendingTasks = (clone $studentTasks)->where('status', 'Pending')->count();

        $totalNotifications = Notification::count();

        $todayMoods = (clone $studentMoods)->whereDate('date', today('Asia/Kuala_Lumpur'))->count();

        $taskCompletion = [
            'completed' => $completedTasks,
            'pending' => $pendingTasks,
        ];
        $todayMoodDistribution = (clone $studentMoods)->whereDate('date', today('Asia/Kuala_Lumpur'))
            ->selectRaw('mood, count(*) as total')
            ->groupBy('mood')
            ->pluck('total', 'mood');
        $recentMoods = Mood::with('user:id,name,student_id,profile_photo_path')
            ->select(['moods.id', 'moods.user_id', 'moods.mood', 'moods.date'])
            ->whereHas('user', fn ($query) => $query->where('role', 'student'))
            ->latest('date')
            ->latest('id')
            ->take(6)
            ->get();
        $recentNotifications = Notification::with('user:id,name')
            ->latest()
            ->take(5)
            ->get();

        return view('admin.dashboard', compact(
            'totalStudents',
            'totalTasks',
            'completedTasks',
            'pendingTasks',
            'totalNotifications',
            'todayMoods',
            'taskCompletion',
            'todayMoodDistribution',
            'recentMoods',
            'recentNotifications'
        ));
    }
}
