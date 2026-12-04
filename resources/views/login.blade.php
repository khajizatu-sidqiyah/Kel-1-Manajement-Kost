@php
    // $role dikirim dari routes/web.php: 'pemilik' atau 'penghuni'
    $isPemilik = ($role ?? 'pemilik') === 'pemilik';
    $roleName  = $isPemilik ? 'Pemilik' : 'Penghuni';
    $roleLain  = $isPemilik ? 'Penghuni' : 'Pemilik';
    $urlLain   = $isPemilik ? '/login/penghuni' : '/login';
@endphp
<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login {{ $roleName }} - KostPro</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Plus+Jakarta+Sans:wght@700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="/css/login.css">
</head>

<body class="page-login">

    <!-- Sprite ikon: <svg class="ic"><use href="#i-nama"/></svg> -->
    <svg width="0" height="0" style="position:absolute" aria-hidden="true">
        <symbol id="i-home" viewBox="0 0 24 24"><path d="M3 11 12 3l9 8"/><path d="M5 9.5V21h14V9.5"/><path d="M9.5 21v-6.5a2.5 2.5 0 0 1 5 0V21"/></symbol>
        <symbol id="i-mail" viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/></symbol>
        <symbol id="i-lock" viewBox="0 0 24 24"><rect x="5" y="11" width="14" height="9" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/></symbol>
        <symbol id="i-eye" viewBox="0 0 24 24"><path d="M2 12s4-7 10-7 10 7 10 7-4 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></symbol>
        <symbol id="i-eyeoff" viewBox="0 0 24 24"><path d="M3 3l18 18M10.5 6.2A10 10 0 0 1 12 5c6 0 10 7 10 7a17 17 0 0 1-3.2 4M6.5 7.5A17 17 0 0 0 2 12s4 7 10 7c1.7 0 3.2-.4 4.5-1.1"/><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"/></symbol>
        <symbol id="i-xcircle" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="m9 9 6 6m0-6-6 6"/></symbol>
        <symbol id="i-login" viewBox="0 0 24 24"><path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/><path d="m10 17 5-5-5-5"/><path d="M15 12H3"/></symbol>
        <symbol id="i-user" viewBox="0 0 24 24"><circle cx="12" cy="8" r="4"/><path d="M4 21c.8-4.2 4-6 8-6s7.2 1.8 8 6"/></symbol>
    </svg>

    <main class="login" id="login" data-role="{{ $role ?? 'pemilik' }}" data-error="{{ $errors->first() }}">

        <!-- Sisi kiri: identitas + ilustrasi rumah (rumah berada di belakang kartu) -->
        <section class="stage">
            <div class="stage-text">
                <div class="brand">
                    <svg class="ic brand-ic"><use href="#i-home"/></svg>
                    <span class="brand-name">Kelola<b>Kost</b></span>
                </div>
                <h2 class="tagline">Kelola Kost Lebih Mudah, Lebih Teratur</h2>
                <p class="tagline-sub">Pantau data kamar, penghuni, dan pembayaran dalam satu sistem.</p>
            </div>
            <img class="house" src="{{ asset('images/rumah-kost.webp') }}" alt="Ilustrasi rumah kost">
        </section>

        <!-- Kartu login -->
        <section class="card">
            <h1 class="login-title">Login {{ $roleName }}</h1>
            <p class="login-sub">{{ $isPemilik ? 'Masuk untuk mengakses dashboard manajemen kost Anda.' : 'Masuk untuk melihat tagihan dan informasi kamar Anda.' }}</p>
            <div class="bar" aria-hidden="true"></div>

            <form id="login-form" class="login-form" method="POST"
                action="{{ $isPemilik ? '/login' : '/login/penghuni' }}">
                @csrf
                <input type="hidden" name="role" value="{{ $role ?? 'pemilik' }}">

                <!-- Email / Username -->
                <div class="field" id="field-email">
                    <label for="email">
                        Email / Username {{ $roleName }}
                        <b class="req" aria-hidden="true">*</b>
                    </label>
                    <div class="input-wrap">
                        <svg class="ic ic-left"><use href="#i-mail"/></svg>
                        <input type="text" id="email" name="email" value="{{ old('email') }}" placeholder="adminkos@gmail.com" autocomplete="username" required>
                        <svg class="ic ic-right ic-error" aria-hidden="true"><use href="#i-xcircle"/></svg>
                    </div>
                </div>

                <!-- Kata sandi -->
                <div class="field" id="field-password">
                    <label for="password">
                        Kata Sandi
                        <b class="req" aria-hidden="true">*</b>
                    </label>
                    <div class="input-wrap">
                        <svg class="ic ic-left"><use href="#i-lock"/></svg>
                        <input type="password" id="password" name="password" placeholder="Masukkan kata sandi" autocomplete="current-password" required>
                        <button type="button" class="toggle-pw" id="toggle-pw" aria-label="Tampilkan kata sandi">
                            <svg class="ic"><use href="#i-eye"/></svg>
                        </button>
                    </div>
                </div>

                <!-- Pesan error (state gagal login) -->
                <div class="login-error" id="login-error" role="alert" hidden>
                    <span></span>
                </div>

                <button type="submit" class="btn btn-primary" id="btn-submit">
                    <svg class="ic"><use href="#i-login"/></svg>
                    <span>Masuk Sebagai {{ $roleName }}</span>
                </button>
            </form>

        </section>
    </main>

    <script src="/js/login.js"></script>
</body>

</html>