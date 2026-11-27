@extends('layouts.auth')

@section('content')
<div class="grid min-h-screen place-items-center">
    <form method="POST" action="{{ route('logout') }}" class="space-y-4 text-center">
        @csrf
        <h1 class="text-xl font-semibold">Sign out of SorSUpport?</h1>
        <button type="submit" class="rounded bg-primary px-4 py-2 text-primary-foreground">Sign out</button>
        <a href="{{ route('dashboard') }}">Cancel</a>
    </form>
</div>
@endsection
