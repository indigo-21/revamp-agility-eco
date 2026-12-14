@extends('layouts.app')
@section('importedStyles')
    @include('includes.datatables-links')
@endsection
@section('content')
    <x-email-template-index :messageTemplates="$messageTemplates" :url="$url" title="28-Day Chaser" />
@endsection
@section('importedScripts')
    @include('includes.datatables-scripts')
    <script src="{{ \App\Support\Asset::url('assets/js/global/table.js') }}"></script>
@endsection
