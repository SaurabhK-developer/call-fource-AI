<?php

namespace App\Http\Controllers;

use App\Models\Agent;
use App\Models\GatewaySetting;
use App\Models\AuditLog;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;
use App\Models\LedgerTransaction;
use App\Models\Organization;
use App\Models\Package;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminController extends Controller
{
    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $user = \App\Models\User::where('email', $credentials['email'])->first();
        if (! $user || ! \Illuminate\Support\Facades\Hash::check($credentials['password'], $user->password)) {
            return response()->json(['message' => 'The email or password is incorrect.'], 422);
        }

        if ($user->two_factor_confirmed_at) {
            $request->session()->put('pending_2fa_user_id', $user->id);
            $request->session()->put('remember_2fa', $request->boolean('remember'));
            return response()->json(['two_factor_required' => true]);
        }

        Auth::login($user, $request->boolean('remember'));

        $request->session()->regenerate();
        AuditLog::record($user, 'auth.login', [], $user->id, $request->ip());

        return response()->json(['user' => $request->user()]);
    }

    public function verifyTwoFactor(Request $request)
    {
        $data = $request->validate(['code' => ['required', 'digits:6']]);
        $userId = $request->session()->get('pending_2fa_user_id');
        $user = \App\Models\User::find($userId);
        abort_unless($user && $user->two_factor_secret, 422, 'Two-factor verification is not pending.');

        $valid = (new Google2FA())->verifyKey($user->two_factor_secret, $data['code']);
        abort_unless($valid, 422, 'The two-factor code is invalid.');

        Auth::login($user, (bool) $request->session()->pull('remember_2fa', false));
        $request->session()->forget('pending_2fa_user_id');
        $request->session()->regenerate();
        AuditLog::record($user, 'auth.2fa_verified', [], $user->id, $request->ip());

        return response()->json(['user' => $user]);
    }

    public function setupTwoFactor(Request $request)
    {
        $user = $request->user();
        $secret = $user->two_factor_secret ?: (new Google2FA())->generateSecretKey();
        if (! $user->two_factor_secret) {
            $user->forceFill(['two_factor_secret' => $secret])->save();
        }
        $qrUri = (new Google2FA())->getQRCodeUrl('Call Force AI', $user->email, $secret);

        return response()->json([
            'secret' => $secret,
            'qr_uri' => $qrUri,
            'confirmed' => (bool) $user->two_factor_confirmed_at,
        ]);
    }

    public function confirmTwoFactor(Request $request)
    {
        $data = $request->validate(['code' => ['required', 'digits:6']]);
        $user = $request->user();
        abort_unless($user->two_factor_secret, 422, 'Generate a two-factor secret first.');
        abort_unless((new Google2FA())->verifyKey($user->two_factor_secret, $data['code']), 422, 'The two-factor code is invalid.');
        $user->forceFill(['two_factor_confirmed_at' => now])->save();
        AuditLog::record($user, 'auth.2fa_enabled', [], $user->id, $request->ip());

        return response()->json(['confirmed' => true]);
    }

    public function auditLogs(Request $request)
    {
        return AuditLog::with('user:id,name,email')
            ->latest()
            ->paginate(25);
    }

    public function logout(Request $request)
    {
        if ($request->user()) {
            AuditLog::record($request->user(), 'auth.logout', [], $request->user()->id, $request->ip());
        }
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['ok' => true]);
    }

    public function me(Request $request)
    {
        return response()->json(['user' => $request->user()]);
    }

    public function dashboard()
    {
        $month = Carbon::now()->startOfMonth();
        $currentMonth = LedgerTransaction::where('created_at', '>=', $month)
            ->selectRaw('COUNT(*) as calls, COALESCE(SUM(revenue), 0) as revenue, COALESCE(SUM(cost), 0) as cost, COALESCE(SUM(profit), 0) as profit')
            ->first();

        $monthExpression = match (DB::getDriverName()) {
            'pgsql' => "TO_CHAR(created_at, 'YYYY-MM')",
            'mysql' => "DATE_FORMAT(created_at, '%Y-%m')",
            default => "strftime('%Y-%m', created_at)",
        };
        $monthly = LedgerTransaction::query()
            ->selectRaw("{$monthExpression} as month, SUM(revenue) as revenue, SUM(cost) as cost")
            ->where('created_at', '>=', now()->subMonths(5)->startOfMonth())
            ->groupBy('month')->orderBy('month')->get();

        return response()->json([
            'organizations' => [
                'active' => Organization::where('status', 'active')->count(),
                'inactive' => Organization::where('status', 'inactive')->count(),
            ],
            'active_agents' => Agent::where('status', 'active')->count(),
            'calls_month' => (int) $currentMonth->calls,
            'revenue' => (float) $currentMonth->revenue,
            'cost' => (float) $currentMonth->cost,
            'profit' => (float) $currentMonth->profit,
            'monthly' => $monthly,
            'recent_transactions' => LedgerTransaction::with(['organization:id,name', 'agent:id,name'])
                ->latest()->limit(8)->get(),
        ]);
    }

    public function organizations(Request $request)
    {
        $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', 'in:active,inactive'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->organizationQuery($request)->paginate($request->integer('per_page', 15));
    }

    private function organizationQuery(Request $request)
    {
        $query = Organization::query()->withCount('agents');
        if ($search = $request->string('search')->toString()) {
            $query->where(function ($builder) use ($search) {
                $builder->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }
        if ($request->filled('status') && in_array($request->status, ['active', 'inactive'], true)) {
            $query->where('status', $request->status);
        }
        foreach (['sms_enabled', 'call_transfer_enabled', 'caller_memory_enabled'] as $feature) {
            if ($request->has($feature)) {
                $query->where($feature, $request->boolean($feature));
            }
        }
        if ($request->filled('from')) {
            $query->whereDate('created_at', '>=', $request->date('from'));
        }
        if ($request->filled('to')) {
            $query->whereDate('created_at', '<=', $request->date('to'));
        }

        return $query->latest();
    }

    public function exportOrganizations(Request $request)
    {
        $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', 'in:active,inactive'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);
        $query = $this->organizationQuery($request);

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Organization', 'Email', 'Industry', 'Status', 'Agents', 'Wallet', 'SMS', 'Call transfer', 'Caller memory', 'Created']);
            $query->chunk(500, function ($organizations) use ($out) {
                foreach ($organizations as $organization) {
                    fputcsv($out, [
                        $organization->name,
                        $organization->email,
                        $organization->industry,
                        $organization->status,
                        $organization->agents_count,
                        $organization->wallet_balance,
                        $organization->sms_enabled ? 'yes' : 'no',
                        $organization->call_transfer_enabled ? 'yes' : 'no',
                        $organization->caller_memory_enabled ? 'yes' : 'no',
                        $organization->created_at,
                    ]);
                }
            });
            fclose($out);
        }, 'call-force-organizations.csv', ['Content-Type' => 'text/csv']);
    }

    public function organization(Organization $organization)
    {
        return response()->json($organization->load([
            'agents:id,organization_id,name,status,direction,call_type',
            'transactions' => fn ($query) => $query->with(['agent:id,name', 'organization:id,name'])->latest()->limit(15),
        ]));
    }

    public function createOrganization(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['nullable', 'email', 'max:190'],
            'industry' => ['nullable', 'string', 'max:80'],
            'sms_enabled' => ['boolean'],
            'call_transfer_enabled' => ['boolean'],
            'caller_memory_enabled' => ['boolean'],
        ]);

        return response()->json(Organization::create($data), 201);
    }

    public function updateOrganization(Request $request, Organization $organization)
    {
        if ($request->boolean('delete')) {
            $organization->delete();

            return response()->json(['ok' => true]);
        }

        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'email' => ['sometimes', 'nullable', 'email', 'max:190'],
            'industry' => ['sometimes', 'nullable', 'string', 'max:80'],
            'status' => ['sometimes', 'in:active,inactive'],
            'sms_enabled' => ['sometimes', 'boolean'],
            'call_transfer_enabled' => ['sometimes', 'boolean'],
            'caller_memory_enabled' => ['sometimes', 'boolean'],
        ]);
        $organization->update($data);

        return response()->json($organization->fresh());
    }

    public function bulkOrganizations(Request $request)
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:100'],
            'ids.*' => ['integer', 'exists:organizations,id'],
            'action' => ['required', 'in:activate,deactivate,delete'],
        ]);
        $organizations = Organization::whereIn('id', $data['ids']);

        if ($data['action'] === 'delete') {
            $organizations->delete();
        } else {
            $organizations->update(['status' => $data['action'] === 'activate' ? 'active' : 'inactive']);
        }

        return response()->json(['updated' => count($data['ids'])]);
    }

    public function agents(Request $request)
    {
        return Agent::with('organization:id,name')
            ->when($request->filled('organization_id'), fn ($q) => $q->where('organization_id', $request->integer('organization_id')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->when($request->filled('direction'), fn ($q) => $q->where('direction', $request->direction))
            ->when($request->filled('call_type'), fn ($q) => $q->where('call_type', $request->call_type))
            ->latest()->paginate(15);
    }

    public function createAgent(Request $request)
    {
        $data = $request->validate([
            'organization_id' => ['required', 'exists:organizations,id'],
            'name' => ['required', 'string', 'max:120'],
            'phone_number' => ['nullable', 'string', 'max:30'],
            'voice' => ['required', 'string', 'max:80'],
            'languages' => ['required', 'array', 'min:1'],
            'languages.*' => ['string', 'max:40'],
            'direction' => ['required', 'in:inbound,outbound,both'],
            'call_type' => ['required', 'in:sip,web'],
            'status' => ['required', 'in:active,inactive'],
            'transfer_enabled' => ['boolean'],
            'transfer_number' => ['nullable', 'string', 'max:30'],
        ]);

        return response()->json(Agent::create($data), 201);
    }

    public function updateAgent(Request $request, Agent $agent)
    {
        $data = $request->validate([
            'organization_id' => ['sometimes', 'exists:organizations,id'],
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'phone_number' => ['sometimes', 'nullable', 'string', 'max:30'],
            'voice' => ['sometimes', 'required', 'string', 'max:80'],
            'languages' => ['sometimes', 'array', 'min:1'],
            'direction' => ['sometimes', 'in:inbound,outbound,both'],
            'call_type' => ['sometimes', 'in:sip,web'],
            'status' => ['sometimes', 'in:active,inactive'],
            'transfer_enabled' => ['sometimes', 'boolean'],
            'transfer_number' => ['sometimes', 'nullable', 'string', 'max:30'],
        ]);
        $agent->update($data);

        return response()->json($agent->fresh());
    }

    public function packages()
    {
        return response()->json([
            'packages' => Package::orderBy('price')->get(),
            'purchases' => DB::table('purchases')->join('organizations', 'organizations.id', '=', 'purchases.organization_id')
                ->join('packages', 'packages.id', '=', 'purchases.package_id')
                ->select('purchases.*', 'organizations.name as organization_name', 'packages.name as package_name')
                ->latest('purchases.created_at')->limit(30)->get(),
        ]);
    }

    public function createPackage(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80', 'unique:packages,name'],
            'price' => ['required', 'numeric', 'min:1'],
            'credits' => ['required', 'integer', 'min:1'],
            'active' => ['boolean'],
        ]);

        return response()->json(Package::create($data), 201);
    }

    public function updatePackage(Request $request, Package $package)
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:80', 'unique:packages,name,'.$package->id],
            'price' => ['sometimes', 'required', 'numeric', 'min:1'],
            'credits' => ['sometimes', 'required', 'integer', 'min:1'],
            'active' => ['sometimes', 'boolean'],
        ]);
        $package->update($data);

        return response()->json($package->fresh());
    }

    public function stripeSettings()
    {
        $setting = GatewaySetting::where('gateway', 'stripe')->first();
        $secret = $setting?->secret_key ?: config('services.stripe.secret');
        $webhook = $setting?->webhook_secret ?: config('services.stripe.webhook_secret');

        return response()->json([
            'configured' => (bool) ($secret && $webhook),
            'secret_key_hint' => $secret ? '••••'.substr($secret, -4) : null,
            'webhook_secret_hint' => $webhook ? '••••'.substr($webhook, -4) : null,
        ]);
    }

    public function updateStripeSettings(Request $request)
    {
        $data = $request->validate([
            'secret_key' => ['nullable', 'string', 'max:255'],
            'webhook_secret' => ['nullable', 'string', 'max:255'],
        ]);
        $setting = GatewaySetting::firstOrNew(['gateway' => 'stripe']);
        foreach (['secret_key', 'webhook_secret'] as $field) {
            if (! empty($data[$field])) {
                $setting->{$field} = $data[$field];
            }
        }
        $setting->save();

        return $this->stripeSettings();
    }

    public function finance(Request $request)
    {
        $request->validate([
            'result' => ['nullable', 'in:profit,loss'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);
        $filters = $request->only(['organization_id', 'from', 'to']);
        $query = LedgerTransaction::with(['organization:id,name', 'agent:id,name']);
        $query->when($request->filled('organization_id'), fn ($q) => $q->where('organization_id', $request->integer('organization_id')));
        $query->when($request->filled('from'), fn ($q) => $q->whereDate('created_at', '>=', $request->date('from')));
        $query->when($request->filled('to'), fn ($q) => $q->whereDate('created_at', '<=', $request->date('to')));
        if ($request->input('result') === 'profit') {
            $query->where('profit', '>', 0);
        } elseif ($request->input('result') === 'loss') {
            $query->where('profit', '<', 0);
        }

        $totals = (clone $query)->selectRaw('SUM(cost) as cost, SUM(revenue) as revenue, SUM(profit) as profit, COUNT(*) as calls')->first();
        $organizations = DB::table('ledger_transactions')
            ->join('organizations', 'organizations.id', '=', 'ledger_transactions.organization_id')
            ->select('organizations.id', 'organizations.name')
            ->selectRaw('SUM(ledger_transactions.cost) as cost, SUM(ledger_transactions.revenue) as revenue, SUM(ledger_transactions.profit) as profit')
            ->when($request->filled('from'), fn ($q) => $q->whereDate('ledger_transactions.created_at', '>=', $request->date('from')))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('ledger_transactions.created_at', '<=', $request->date('to')))
            ->when($request->input('result') === 'profit', fn ($q) => $q->havingRaw('SUM(ledger_transactions.profit) > 0'))
            ->when($request->input('result') === 'loss', fn ($q) => $q->havingRaw('SUM(ledger_transactions.profit) < 0'))
            ->groupBy('organizations.id', 'organizations.name')->orderByDesc('profit')->get();

        return response()->json([
            'totals' => $totals,
            'organizations' => $organizations->map(function ($row) {
                $row->margin = $row->revenue > 0 ? round($row->profit / $row->revenue * 100, 1) : 0;
                return $row;
            }),
            'transactions' => $query->latest()->paginate(20),
            'filters' => $filters,
        ]);
    }

    public function exportFinance(Request $request): StreamedResponse
    {
        $request->validate([
            'result' => ['nullable', 'in:profit,loss'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);
        $query = LedgerTransaction::with(['organization:id,name', 'agent:id,name'])
            ->when($request->filled('organization_id'), fn ($q) => $q->where('organization_id', $request->integer('organization_id')))
            ->when($request->filled('from'), fn ($q) => $q->whereDate('created_at', '>=', $request->date('from')))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('created_at', '<=', $request->date('to')))
            ->when($request->input('result') === 'profit', fn ($q) => $q->where('profit', '>', 0))
            ->when($request->input('result') === 'loss', fn ($q) => $q->where('profit', '<', 0));

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Organization', 'Agent', 'Type', 'Cost', 'Revenue', 'Profit / loss', 'Date']);
            $query->orderBy('id')->chunk(500, function ($rows) use ($out) {
                foreach ($rows as $row) {
                    fputcsv($out, [$row->organization?->name, $row->agent?->name, $row->type, $row->cost, $row->revenue, $row->profit, $row->created_at]);
                }
            });
            fclose($out);
        }, 'call-force-finance.csv', ['Content-Type' => 'text/csv']);
    }
}
