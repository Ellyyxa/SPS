<?php

// Settings: daily minutes, session minutes, break minutes, horizon.
// Tasks: synthetic title, due-date offset from 2026-12-01, priority, difficulty.
// Last value: independently specified minimum unscheduled minutes.
return [
    'deadline-today' => [[60, 30, 5, 3], [['Lab worksheet', 0, 'High', 1], ['Reading', 2, 'Low', 1]], 0],
    'mixed-priorities' => [[30, 30, 0, 3], [['Optional practice', 0, 'Low', 1], ['Quiz review', 0, 'High', 1], ['Summary', 2, 'Medium', 1]], 30],
    'hard-task' => [[60, 30, 10, 3], [['Circuit design', 2, 'High', 3]], 0],
    'limited-time' => [[15, 30, 5, 3], [['Safety workbook', 0, 'High', 2]], 45],
    'seven-day' => [[25, 25, 5, 7], [['Portfolio', 6, 'Medium', 3], ['Vocabulary', 5, 'Low', 2]], 0],
    'overdue' => [[45, 30, 5, 3], [['Late lab notes', -2, 'High', 2], ['Current quiz', 0, 'High', 1]], 0],
    'overloaded' => [[30, 30, 5, 3], [['Exam practice', 0, 'High', 3], ['Report outline', 0, 'Medium', 2]], 120],
    'empty-pending' => [[60, 25, 5, 3], [], 0],
    'long-break' => [[60, 25, 20, 3], [['Mock paper', 0, 'High', 2]], 20],
    'mixed-workload' => [[75, 30, 10, 7], [['Short quiz', 0, 'High', 1], ['Project', 3, 'High', 3], ['Reading pack', 6, 'Medium', 2], ['Revision', 8, 'Low', 3]], 0],
];
