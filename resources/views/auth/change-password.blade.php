<x-layouts.app>
    <section class="login card">
        <h1>Cambiar contraseña</h1>
        <p class="muted">Debe cambiar su contraseña antes de continuar. Use al menos 12 caracteres.</p>
        @if($errors->any())<div class="alert error" role="alert">{{ $errors->first() }}</div>@endif
        <form method="POST" action="{{ route('password.update') }}" class="stack">
            @csrf
            <x-input label="Contraseña actual" name="current_password" type="password" required autofocus autocomplete="current-password" />
            <x-input label="Nueva contraseña" name="password" type="password" required minlength="12" maxlength="128" autocomplete="new-password" />
            <x-input label="Confirmar nueva contraseña" name="password_confirmation" type="password" required minlength="12" maxlength="128" autocomplete="new-password" />
            <button>Guardar contraseña</button>
        </form>
    </section>
</x-layouts.app>
