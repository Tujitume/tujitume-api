@extends('admin.layout.mainlayout_admin')

@section('content')
<div class="page-wrapper">
  <div class="content container-fluid">
    <div class="page-header"><h3 class="page-title">Action and policy records</h3></div>
    <form method="get" class="card card-body mb-3">
      <div class="row">
        <div class="col-md-5"><label for="audit-email">Email</label><input id="audit-email" name="email" type="search" class="form-control" value="{{ $email }}" placeholder="Search account or applicant email"></div>
        <div class="col-md-4"><label for="audit-action">Action</label><input id="audit-action" name="action" type="search" class="form-control" value="{{ $action }}" placeholder="e.g. account_creation"></div>
        <div class="col-md-3 d-flex align-items-end"><button type="submit" class="btn btn-primary">Search</button></div>
      </div>
    </form>
    <div class="card"><div class="card-body table-responsive">
      <table class="table table-hover">
        <thead><tr><th>Who</th><th>Action</th><th>Related record</th><th>Recorded (UTC)</th><th>Exact statement</th><th>Policy links and versions</th></tr></thead>
        <tbody>
          @forelse($records as $record)
            @php
              $personEmail = $record->user_email ?: ($record->application_email ?: ($record->request_email ?: ($record->lead_email ?: $record->prospect_email)));
              $policies = json_decode($record->policies, true) ?: [];
            @endphp
            <tr>
              <td>{{ trim($record->first_name.' '.$record->last_name) ?: 'Guest' }}<br><small>{{ $personEmail ?: 'No email retained' }}</small><br><small>User ID: {{ $record->user_id ?: '—' }}</small></td>
              <td>{{ str_replace('_', ' ', $record->action) }}</td>
              <td>{{ $record->subject_type ?: '—' }} #{{ $record->subject_id ?: '—' }}</td>
              <td>{{ $record->accepted_at }}</td>
              <td style="min-width:16rem">{{ $record->statement }}</td>
              <td style="min-width:14rem">
                @foreach($policies as $name => $policy)
                  @if(is_array($policy) && isset($policy['url']))
                    <div><a href="{{ $policy['url'] }}" target="_blank" rel="noopener noreferrer">{{ $policy['type'] ?? (is_string($name) ? $name : 'Policy') }}</a> · {{ $policy['version'] ?? 'unversioned' }}</div>
                  @endif
                @endforeach
              </td>
            </tr>
          @empty
            <tr><td colspan="6">No records found.</td></tr>
          @endforelse
        </tbody>
      </table>
      {{ $records->links() }}
    </div></div>
  </div>
</div>
@endsection
