@extends('layouts.dashboard')

@section('title', 'Komplain & Kerusakan')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/komplain.css') }}?v={{ filemtime(public_path('css/komplain.css')) }}">
@endpush

@section('content')

    <!-- Judul halaman -->
    <section class="page-head page-head--plain">
        <span class="tile"><svg class="i"><use href="#i-tools"/></svg></span>
        <div class="page-head-text">
            <h1>Komplain &amp; Kerusakan</h1>
            <p>Pantau laporan komplain dan kerusakan fasilitas dari penghuni kost.</p>
        </div>
    </section>

    <!-- Isi halaman: fitur masih dalam pengembangan -->
    <section class="dev-card" aria-label="Status fitur">
        <h2 class="dev-text">Masih dalam proses pengembangan</h2>
    </section>

@endsection
