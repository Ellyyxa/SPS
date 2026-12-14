<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Mood extends Model
{
    protected function casts(): array
    {
        return ['date' => 'date'];
    }

    protected $fillable = [
        'user_id',
        'mood',
        'note',
        'date',
        'synthetic_dataset_id',
    ];


    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
