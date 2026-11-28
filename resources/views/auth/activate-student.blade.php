<x-guest-layout>
    <h1 class="text-xl font-bold">Activate your student account</h1>

    <p id="activation-feedback" class="mt-3 text-sm" role="status" aria-live="polite"></p>
    <noscript><p class="mt-3">Enable JavaScript and reopen the link in your activation email.</p></noscript>

    <form id="student-activation" method="POST" action="{{ route('student.activation.store') }}"
          class="mt-4 space-y-4" hidden>
        @csrf
        <div>
            <x-input-label for="password" value="Choose a password" />
            <x-text-input id="password" class="mt-1 block w-full" type="password" name="password"
                          autocomplete="new-password" maxlength="72" required />
        </div>
        <div>
            <x-input-label for="password_confirmation" value="Confirm password" />
            <x-text-input id="password_confirmation" class="mt-1 block w-full" type="password"
                          name="password_confirmation" autocomplete="new-password" maxlength="72" required />
        </div>
        <x-primary-button>Activate account</x-primary-button>
    </form>

    <a href="{{ route('login') }}" class="mt-4 inline-block text-sm font-semibold text-blue-700">Go to sign in</a>

    <script>
        (() => {
            const link = window.location.hash.match(/^#([1-9][0-9]*):([a-f0-9]{64})$/);
            const form = document.getElementById('student-activation');
            const feedback = document.getElementById('activation-feedback');
            if (!link) {
                feedback.textContent = 'Open the individual link from your SPS activation email.';
                return;
            }

            window.history.replaceState(null, '', window.location.pathname);
            form.hidden = false;
            form.addEventListener('submit', async (event) => {
                event.preventDefault();
                const button = form.querySelector('button');
                const payload = new FormData(form);
                payload.set('student', link[1]);
                payload.set('activation_token', link[2]);
                button.disabled = true;

                try {
                    const response = await fetch(form.action, {
                        method: 'POST',
                        headers: { Accept: 'application/json' },
                        body: payload,
                    });
                    const result = await response.json();
                    if (response.ok) {
                        form.reset();
                        form.hidden = true;
                    }
                    feedback.textContent = result.message || 'Reopen the activation link and try again.';
                } catch {
                    feedback.textContent = 'The request could not be completed. Reopen the activation link and try again.';
                } finally {
                    button.disabled = false;
                }
            });
        })();
    </script>
</x-guest-layout>
