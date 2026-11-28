<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\StudentActivation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

class StudentActivationController extends Controller
{
    private const HEADERS = ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer'];

    public function show()
    {
        return response()->view('auth.activate-student', [], 200, self::HEADERS);
    }

    public function store(Request $request, StudentActivation $activation)
    {
        $link = Validator::make($request->only('student', 'activation_token'), [
            'student' => ['required', 'integer', 'min:1'],
            'activation_token' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
        ]);

        if ($link->fails()) {
            return $this->invalidLink();
        }

        $password = Validator::make($request->only('password', 'password_confirmation'), [
            'password' => ['bail', 'required', 'string', 'confirmed', Password::defaults(),
                function (string $attribute, string $value, \Closure $fail): void {
                    if (strlen($value) > 72 || str_contains($value, "\0")) {
                        $fail('Choose a password of at most 72 bytes with no null characters.');
                    }
                },
            ],
        ]);

        if ($password->fails()) {
            return response()->json(['message' => $password->errors()->first('password')], 422, self::HEADERS);
        }

        $data = $link->validated();
        try {
            $activated = $activation->activate((int) $data['student'], $data['activation_token'], $password->validated()['password']);
        } catch (\Throwable) {
            return response()->json([
                'message' => 'Activation is temporarily unavailable. Please try again.',
            ], 503, self::HEADERS);
        }

        if (! $activated) {
            return $this->invalidLink();
        }

        return response()->json(['message' => 'Account activated. You can now sign in.'], 200, self::HEADERS);
    }

    private function invalidLink()
    {
        return response()->json([
            'message' => 'This activation link is invalid, expired or already used. Contact your administrator if you need a new invitation.',
        ], 422, self::HEADERS);
    }
}
