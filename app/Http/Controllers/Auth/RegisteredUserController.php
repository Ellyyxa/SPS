<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class RegisteredUserController extends Controller
{
    /**
     * Display the registration view.
     */
    public function create(): View
    {
        return view('auth.register');
    }

    /**
     * Handle an incoming registration request.
     *
     * @throws ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        $request->validate([
    'student_id' => ['required', 'unique:'.User::class],
    'name' => ['required', 'string', 'max:255'],
    'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:'.User::class],
    'programme' => ['required', 'string', Rule::in(array_keys(config('academic.programmes')))],
    'course' => ['required', 'string', Rule::in(array_keys(config('academic.courses')))],
    'semester' => ['required', 'string', Rule::in(array_keys(config('academic.semesters')))],
    'password' => ['required', 'confirmed', Rules\Password::defaults()],
]);

        $user = User::create([
    'student_id' => $request->student_id,
    'name' => $request->name,
    'email' => $request->email,
    'programme' => $request->programme,
    'course' => $request->course,
    'semester' => $request->semester,
    'role' => 'student',
    'password' => Hash::make($request->password),
]);

        event(new Registered($user));

        Auth::login($user);

        return redirect(route('dashboard', absolute: false));
    }
}
