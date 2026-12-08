<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ActionAcknowledgementAdminController extends Controller
{
    public function index(Request $request)
    {
        $filters = $request->validate([
            'email' => ['nullable', 'string', 'max:191'],
            'action' => ['nullable', 'string', 'max:80'],
        ]);

        $records = DB::table('action_acknowledgements as a')
            ->leftJoin('users as u', 'u.id', '=', 'a.user_id')
            ->leftJoin('program_applications as pa', function ($join) {
                $join->on('pa.id', '=', 'a.subject_id')->where('a.subject_type', '=', 'program_application');
            })
            ->leftJoin('demo_requests as dr', function ($join) {
                $join->on('dr.id', '=', 'a.subject_id')->where('a.subject_type', '=', 'demo_request');
            })
            ->leftJoin('commercial_leads as cl', function ($join) {
                $join->on('cl.id', '=', 'a.subject_id')->where('a.subject_type', '=', 'commercial_lead');
            })
            ->leftJoin('prospects as p', function ($join) {
                $join->on('p.id', '=', 'a.subject_id')->where('a.subject_type', '=', 'marketing_prospect');
            })
            ->select('a.*', 'u.email as user_email', 'u.first_name', 'u.last_name',
                'pa.contact_person_email as application_email', 'dr.email as request_email',
                'cl.contact_email as lead_email', 'p.email as prospect_email');

        if ($email = trim((string) ($filters['email'] ?? ''))) {
            $records->where(function ($query) use ($email) {
                foreach (['u.email', 'pa.contact_person_email', 'dr.email', 'cl.contact_email', 'p.email'] as $column) {
                    $query->orWhere($column, 'like', '%'.$email.'%');
                }
            });
        }
        if ($action = trim((string) ($filters['action'] ?? ''))) {
            $records->where('a.action', $action);
        }

        return view('admin.action-acknowledgements', [
            'records' => $records->orderByDesc('a.id')->paginate(30)->withQueryString(),
            'email' => $email ?? '',
            'action' => $action ?? '',
        ]);
    }
}
