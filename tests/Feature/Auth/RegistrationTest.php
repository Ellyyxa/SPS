<?php

beforeEach(function () {
    config(['student_onboarding.public_registration_enabled' => true]);
});

test('registration screen can be rendered', function () {
    $response = $this->get('/register');

    $response->assertStatus(200);
});

test('new users can register', function () {
    $response = $this->post('/register', [
        'name' => 'Test User',
        'email' => 'test@example.com',
        'student_id' => 'REGISTRATION-FIXTURE',
        'programme' => 'SVM',
        'course' => 'KPD',
        'semester' => '3',
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    $this->assertAuthenticated();
    $response->assertRedirect(route('dashboard', absolute: false));
});
