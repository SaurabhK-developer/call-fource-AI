<?php

namespace App\Http\Controllers;

use App\Jobs\RunCampaignJob;
use App\Models\Agent;
use App\Models\Campaign;
use App\Models\CampaignContact;
use App\Models\Organization;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class CampaignController extends Controller
{
    public function index(Request $request)
    {
        return Campaign::with(['organization:id,name', 'agent:id,name'])
            ->withCount('contacts')
            ->withCount(['contacts as finished_count' => fn ($q) => $q->whereIn('status', ['ended', 'declined', 'unanswered', 'failed', 'cancelled'])])
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->when($request->filled('organization_id'), fn ($q) => $q->where('organization_id', $request->integer('organization_id')))
            ->latest()->paginate(15);
    }

    public function show(Campaign $campaign)
    {
        return response()->json($campaign->load(['contacts' => fn ($q) => $q->orderBy('id')])
            ->loadCount(['contacts as pending_count' => fn ($q) => $q->where('status', 'pending')])
            ->loadCount(['contacts as dialing_count' => fn ($q) => $q->whereIn('status', ['dialing', 'in_progress'])])
            ->loadCount(['contacts as ended_count' => fn ($q) => $q->where('status', 'ended')])
            ->loadCount(['contacts as declined_count' => fn ($q) => $q->where('status', 'declined')])
            ->loadCount(['contacts as unanswered_count' => fn ($q) => $q->where('status', 'unanswered')])
            ->loadCount(['contacts as failed_count' => fn ($q) => $q->where('status', 'failed')])
            ->loadCount(['contacts as cancelled_count' => fn ($q) => $q->where('status', 'cancelled')]));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'organization_id' => ['required', 'exists:organizations,id'],
            'agent_id' => ['required', 'exists:agents,id'],
            'name' => ['required', 'string', 'max:120'],
            'outbound_number' => ['required', 'regex:/^\+[1-9]\d{7,14}$/'],
            'contacts_file' => ['required', 'file', 'mimes:csv,txt,xlsx', 'max:5120'],
            'concurrency_limit' => ['nullable', 'integer', 'min:1', 'max:20'],
        ]);

        $rows = $this->readContacts($request->file('contacts_file')->getRealPath());
        abort_if(count($rows) > 1000, 422, 'A campaign can contain at most 1,000 unique contacts.');
        abort_if(count($rows) === 0, 422, 'The CSV does not contain any valid contacts.');

        $campaign = DB::transaction(function () use ($data, $rows) {
            $organization = Organization::whereKey($data['organization_id'])->lockForUpdate()->firstOrFail();
            $agent = Agent::whereKey($data['agent_id'])
                ->where('organization_id', $organization->id)
                ->lockForUpdate()->firstOrFail();
            abort_unless($organization->status === 'active' && $agent->status === 'active', 422, 'Choose an active organization and agent.');
            abort_if(
                Campaign::where('agent_id', $agent->id)->whereIn('status', ['queued', 'running', 'paused'])->exists(),
                422,
                'This agent already has an active campaign.',
            );
            $activeNumbers = CampaignContact::query()
                ->whereIn('phone_number', array_column($rows, 'phone_number'))
                ->whereHas('campaign', fn ($q) => $q->where('organization_id', $organization->id)->whereIn('status', ['queued', 'running', 'paused']))
                ->pluck('phone_number')->all();
            abort_if($activeNumbers, 422, 'Some phone numbers are already in another active campaign.');

            $campaign = Campaign::create([
                'organization_id' => $organization->id,
                'agent_id' => $data['agent_id'],
                'name' => $data['name'],
                'outbound_number' => $data['outbound_number'],
                'status' => 'queued',
                'concurrency_limit' => $data['concurrency_limit'] ?? 3,
            ]);
            $campaign->contacts()->createMany($rows);

            return $campaign;
        });
        RunCampaignJob::dispatch($campaign->id);

        return response()->json($campaign->loadCount('contacts'), 201);
    }

    public function pause(Campaign $campaign)
    {
        DB::transaction(function () use ($campaign) {
            $locked = Campaign::whereKey($campaign->id)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($locked->status, ['queued', 'running'], true), 422, 'Only queued or running campaigns can be paused.');
            $locked->update(['status' => 'paused']);
        });

        return response()->json(['status' => 'paused']);
    }

    public function resume(Campaign $campaign)
    {
        DB::transaction(function () use ($campaign) {
            $locked = Campaign::whereKey($campaign->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->status === 'paused', 422, 'Only paused campaigns can be resumed.');
            $locked->update(['status' => 'running']);
        });
        RunCampaignJob::dispatch($campaign->id);

        return response()->json(['status' => 'running']);
    }

    public function stop(Campaign $campaign)
    {
        DB::transaction(function () use ($campaign) {
            $locked = Campaign::whereKey($campaign->id)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($locked->status, ['queued', 'running', 'paused'], true), 422, 'This campaign cannot be stopped.');
            $locked->update(['status' => 'stopped']);
            $locked->contacts()->whereIn('status', ['pending', 'dialing', 'in_progress'])->update([
                'status' => 'cancelled',
                'updated_at' => now(),
            ]);
        });

        return response()->json(['status' => 'stopped']);
    }

    public function report(Campaign $campaign): StreamedResponse
    {
        $format = request()->query('format', 'csv');
        if ($format === 'xlsx') {
            $spreadsheet = new Spreadsheet();
            $sheet = $spreadsheet->getActiveSheet();
            $sheet->fromArray(['Phone', 'Name', 'Context', 'Status', 'Attempts', 'Duration (seconds)']);
            $rowNumber = 2;
            $campaign->contacts()->orderBy('id')->chunk(500, function ($contacts) use ($sheet, &$rowNumber) {
                foreach ($contacts as $contact) {
                    $sheet->fromArray([
                        $contact->phone_number,
                        $contact->name,
                        $contact->context,
                        $contact->status,
                        $contact->attempts,
                        $contact->duration_seconds,
                    ], null, 'A'.$rowNumber++);
                }
            });

            $temp = tempnam(sys_get_temp_dir(), 'campaign-report-');
            (new Xlsx($spreadsheet))->save($temp);
            $spreadsheet->disconnectWorksheets();

            return response()->download($temp, 'campaign-'.$campaign->id.'-report.xlsx', [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ]);
        }

        return response()->streamDownload(function () use ($campaign) {
            $out = fopen('php://output', 'w');
            $customColumns = $campaign->contacts()->value('custom_data') ?? [];
            $customColumns = array_keys(is_string($customColumns) ? (json_decode($customColumns, true) ?? []) : (array) $customColumns);
            fputcsv($out, array_merge(['Phone', 'Name', 'Context', 'Status', 'Attempts', 'Duration (seconds)'], $customColumns));
            $campaign->contacts()->orderBy('id')->chunk(500, function ($contacts) use ($out) {
                foreach ($contacts as $contact) {
                    fputcsv($out, [
                        $contact->phone_number, $contact->name, $contact->context,
                        $contact->status, $contact->attempts, $contact->duration_seconds,
                        ...array_map(fn ($column) => $contact->custom_data[$column] ?? '', $customColumns),
                    ]);
                }
            });
            fclose($out);
        }, 'campaign-'.$campaign->id.'-report.csv', ['Content-Type' => 'text/csv']);
    }

    private function readContacts(string $path): array
    {
        $extension = strtolower(pathinfo(request()->file('contacts_file')->getClientOriginalName(), PATHINFO_EXTENSION));
        if ($extension === 'xlsx') {
            $spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($path);
            $rows = $spreadsheet->getActiveSheet()->toArray(null, true, true, true);
            $spreadsheet->disconnectWorksheets();
            $header = array_map(fn ($value) => strtolower(trim((string) $value)), array_values(array_shift($rows) ?: []));
            return $this->parseContactRows($header, $rows);
        }

        $stream = fopen($path, 'r');
        if ($stream === false) {
            abort(422, 'The uploaded CSV could not be read.');
        }
        $header = fgetcsv($stream);
        if (! $header || ! in_array('phone', array_map(fn ($value) => strtolower(trim($value)), $header), true)) {
            fclose($stream);
            abort(422, 'The CSV must include a phone column.');
        }
        $header = array_map(fn ($value) => strtolower(trim($value)), $header);
        $phoneIndex = array_search('phone', $header, true);
        $nameIndex = array_search('name', $header, true);
        $contextIndex = array_search('context', $header, true);
        $contacts = [];
        $seen = [];
        $line = 1;
        while (($row = fgetcsv($stream)) !== false) {
            $line++;
            $phone = trim((string) ($row[$phoneIndex] ?? ''));
            if ($phone === '') {
                continue;
            }
            if (! preg_match('/^\+[1-9]\d{7,14}$/', $phone)) {
                fclose($stream);
                abort(422, "Phone number on CSV row {$line} must use E.164 format.");
            }
            if (isset($seen[$phone])) {
                continue;
            }
            $seen[$phone] = true;
            $custom = [];
            foreach ($header as $index => $column) {
                if (! in_array($column, ['phone', 'name', 'context'], true)) {
                    $custom[$column] = $row[$index] ?? '';
                }
            }
            $contacts[] = [
                'phone_number' => $phone,
                'name' => $nameIndex === false ? null : ($row[$nameIndex] ?? null),
                'context' => $contextIndex === false ? null : ($row[$contextIndex] ?? null),
                'custom_data' => $custom,
                'status' => 'pending',
                'attempts' => 0,
            ];
        }
        fclose($stream);

        return $contacts;
    }

    private function parseContactRows(array $header, array $rows): array
    {
        if (! in_array('phone', $header, true)) {
            abort(422, 'The spreadsheet must include a phone column.');
        }
        $phoneIndex = array_search('phone', $header, true);
        $nameIndex = array_search('name', $header, true);
        $contextIndex = array_search('context', $header, true);
        $contacts = [];
        $seen = [];
        $keys = array_keys($rows);
        foreach ($rows as $row) {
            $values = array_values($row);
            $phone = trim((string) ($values[$phoneIndex] ?? ''));
            if (! preg_match('/^\+[1-9]\d{7,14}$/', $phone) || isset($seen[$phone])) {
                continue;
            }
            $seen[$phone] = true;
            $custom = [];
            foreach ($header as $index => $column) {
                if (! in_array($column, ['phone', 'name', 'context'], true)) {
                    $custom[$column] = $values[$index] ?? '';
                }
            }
            $contacts[] = [
                'phone_number' => $phone,
                'name' => $nameIndex === false ? null : ($values[$nameIndex] ?? null),
                'context' => $contextIndex === false ? null : ($values[$contextIndex] ?? null),
                'custom_data' => $custom,
                'status' => 'pending',
                'attempts' => 0,
            ];
        }

        return $contacts;
    }
}
