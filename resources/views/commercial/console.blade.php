@extends('admin.layout.mainlayout_admin')

{{--
  Commercial staff console: requests, prices, proposals, contracts, invoices and the pricing settings.
  A small hash-routed page over the staff JSON API at /api/v1/commercial/admin (admin session + CSRF). Every page shows one
  next step and comes filled in; what is rarely needed sits under "More".
  INTERNAL: shows costs and margins. Customer previews are rendered from the customer whitelist endpoint.
--}}
@section('content')
<div class="page-wrapper">
<div class="content container-fluid" id="cc-root" data-api="/api/v1/commercial/admin" data-csrf="{{ csrf_token() }}">
    <div class="page-header d-flex align-items-center justify-content-between flex-wrap">
        <div><h3 class="page-title mb-0">Commercial</h3><div class="text-muted small">Requests, proposals, contracts and invoices</div></div>
        <div class="small text-muted" id="cc-me"></div>
    </div>
    <ul class="nav nav-tabs mb-3" id="cc-nav">
        @foreach(['requests' => 'Requests', 'proposals' => 'Proposals', 'contracts' => 'Contracts', 'billing' => 'Invoices & payments', 'settings' => 'Pricing settings', 'reports' => 'Reports', 'health' => 'Health'] as $key => $label)
            <li class="nav-item"><a class="nav-link" data-tab="{{ $key }}" href="#/{{ $key }}">{{ $label }}</a></li>
        @endforeach
        {{-- Only with a second approver (COMMERCIAL_SINGLE_ADMIN=false) --}}
        @foreach(['approvals' => 'Approvals', 'concessions' => 'Concessions'] as $key => $label)
            <li class="nav-item d-none" data-four-eyes><a class="nav-link" data-tab="{{ $key }}" href="#/{{ $key }}">{{ $label }}</a></li>
        @endforeach
    </ul>
    <div id="cc-flash" role="status" aria-live="polite"></div>
    <div id="cc-view"><div class="text-muted p-4">Loading…</div></div>
</div>
</div>

@include('commercial.console.styles')
<script>
(function () {
    'use strict';
    @include('commercial.console.core')
    @include('commercial.console.requests')
    @include('commercial.console.calculator')
    @include('commercial.console.proposals')
    @include('commercial.console.contracts')
    @include('commercial.console.billing')
    @include('commercial.console.settings')
    @include('commercial.console.reports')
    @include('commercial.console.boot')
})();
</script>
@endsection
