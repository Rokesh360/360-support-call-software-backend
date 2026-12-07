<?php

namespace App\Http\Controllers;

use App\Http\Requests\ExotelStatusWebhookRequest;
use App\Http\Requests\ListCallsRequest;
use App\Http\Requests\StoreCallRequest;
use App\Http\Requests\UpdateCallRequest;
use App\Http\Requests\UpdateEmployeeCallRequest;
use App\Models\Call;
use App\Repositories\CallRepository;
use App\Services\ExotelService;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class CallController extends Controller
{
    public function __construct(
        private ExotelService $exotel,
        private CallRepository $calls
    ) {}

    /** GET /api/calls */
    public function index(ListCallsRequest $request)
    {
        $exotel = $this->refreshExotelCalls();

        return $this->paginatedResponse(
            $this->calls->paginate($request->validated()),
            $exotel
        );
    }

    /** GET /api/calls/failed */
    public function failed()
    {
        $exotel = $this->refreshExotelCalls();

        return $this->paginatedResponse(
            $this->calls->paginateFailed(),
            $exotel
        );
    }

    /** GET /api/employee/calls */
    public function employeeIndex(ListCallsRequest $request)
    {
        return response()->json(
            $this->calls->paginateForEmployee(
                $request->user(),
                $request->validated()
            )->toArray()
        );
    }

    /** GET /api/employee/calls/failed */
    public function employeeFailed(Request $request)
    {
        return response()->json(
            $this->calls->paginateFailedForEmployee(
                $request->user()
            )->toArray()
        );
    }

    /** GET /api/employee/calls/{call} */
    public function employeeShow(Request $request, Call $call)
    {
        return $this->calls->findForEmployee(
            $request->user(),
            $call
        ) ?? abort(404);
    }

    /** GET /api/employee/calls/{call}/recording */
    public function employeeRecording(Request $request, Call $call)
    {
        $call = $this->calls->findForEmployee(
            $request->user(),
            $call
        );

        abort_unless($call, 404);

        return $this->recording($call);
    }

    /** POST /api/calls */
    public function store(StoreCallRequest $request)
    {
        $data = $request->validated();

        $call = $this->calls->createOutgoing(
            $request->user()->id,
            $data
        );

        try {
            $res = $this->exotel->connectCall(
                $data['agent_number'],
                $data['customer_number'],
                (string) $call->id
            );

            $call = $this->calls->updateFromExotel($call, [
                'Sid' => $res['Sid'] ?? null,
                'Status' => $res['Status'] ?? 'queued',
                'Direction' => 'outbound',
                'From' => $data['agent_number'],
                'To' => $data['customer_number'],
                'StartTime' => now()->toIso8601String(),
                'EventType' => 'call_initiated',
            ]);
        } catch (Throwable $e) {
            Log::error('Exotel connect failed', [
                'call_id' => $call->id,
                'error' => $e->getMessage(),
            ]);

            $this->calls->updateFromExotel($call, [
                'Status' => 'failed',
                'Direction' => 'outbound',
                'EventType' => 'call_failed',
            ]);

            return response()->json([
                'message' => 'Could not place the call. Check Exotel credentials and numbers.',
            ], 502);
        }

        return response()->json($call, 201);
    }

    /** GET /api/calls/{call} */
    public function show(Call $call)
    {
        $call->load([
            'user',
            'latestLog',
            'logs' => fn($query) => $query->orderBy('id'),
        ]);

        $this->calls->attachContactNamesTo($call);

        return $call;
    }

    /** PATCH /api/employee/calls/{call} */
    public function employeeUpdate(
        UpdateEmployeeCallRequest $request,
        Call $call
    ) {
        $call = $this->calls->findForEmployee(
            $request->user(),
            $call
        );

        abort_unless($call, 404);

        abort_unless(
            $call->latestLog?->status === 'completed',
            422,
            'You can update the outcome only after the call is completed.'
        );

        return $this->calls->updateDisposition(
            $call,
            $request->validated()
        );
    }

    /** GET /api/employee/calls/stats */
    public function employeeStats(Request $request)
    {
        $user = $request->user();

        $base = fn() => Call::query()
            ->where('user_id', $user->id);

        $pending = fn() => $base()->whereHas(
            'latestLog',
            function (Builder $query) {
                $query->where('status', 'completed')
                    ->whereNull('disposition');
            }
        );

        $pendingCalls = $pending()
            ->with('latestLog')
            ->get();

        $byDate = $pendingCalls
            ->groupBy(function (Call $call) {
                $date = $call->latestLog?->started_at
                    ?? $call->created_at;

                return Carbon::parse($date)
                    ->setTimezone('Asia/Kolkata')
                    ->toDateString();
            })
            ->map->count()
            ->sortKeysDesc()
            ->take(60)
            ->map(fn($count, $date) => [
                'date' => $date,
                'count' => $count,
            ])
            ->values();

        return response()->json([
            'total' => $base()->count(),

            'completed' => $base()
                ->whereHas('latestLog', function (Builder $query) {
                    $query->where('status', 'completed');
                })
                ->count(),

            'resolved' => $base()
                ->whereHas('latestLog', function (Builder $query) {
                    $query->where('disposition', 'resolved');
                })
                ->count(),

            'follow_up' => $base()
                ->whereHas('latestLog', function (Builder $query) {
                    $query->where('disposition', 'follow-up');
                })
                ->count(),

            'escalated' => $base()
                ->whereHas('latestLog', function (Builder $query) {
                    $query->where('disposition', 'escalated');
                })
                ->count(),

            'pending' => $pending()->count(),

            'failed' => $base()
                ->whereHas('latestLog', function (Builder $query) {
                    $query->whereIn(
                        'status',
                        \App\Repositories\CallRepository::UNSUCCESSFUL
                    );
                })
                ->count(),

            'pending_by_date' => $byDate,
        ]);
    }

    /** GET /api/calls/{call}/recording */
    public function recording(Call $call)
    {
        $recordingUrl = $call->latestLog?->recording_url;

        abort_unless(
            $recordingUrl,
            404,
            'No recording is available for this call.'
        );

        $parts = parse_url($recordingUrl);

        abort_unless(
            ($parts['scheme'] ?? '') === 'https' &&
                str_ends_with($parts['host'] ?? '', '.exotel.com'),
            422,
            'Unsupported recording host.'
        );

        $upstream = Http::withBasicAuth(
            config('exotel.api_key'),
            config('exotel.api_token')
        )
            ->timeout(30)
            ->withOptions(['stream' => true])
            ->get($recordingUrl);

        if ($upstream->failed()) {
            Log::warning('Recording fetch failed', [
                'call' => $call->id,
                'status' => $upstream->status(),
            ]);

            abort(502, 'Could not fetch the recording from Exotel.');
        }

        $body = $upstream->toPsrResponse()->getBody();

        return response()->stream(function () use ($body) {
            while (! $body->eof()) {
                echo $body->read(8192);
                flush();
            }
        }, 200, array_filter([
            'Content-Type' => 'audio/mpeg',
            'Content-Length' => $upstream->header('Content-Length'),
            'Cache-Control' => 'private, max-age=3600',
        ]));
    }

    /** PATCH /api/calls/{call} */
    public function update(UpdateCallRequest $request, Call $call)
    {
        return $this->calls->update(
            $call,
            $request->validated()
        );
    }

    /** POST /api/calls/{call}/sync */
    public function sync(Call $call)
    {
        $callSid = $call->latestLog?->call_sid;

        abort_unless(
            $callSid,
            422,
            'Call has no Exotel SID yet.'
        );

        return $this->calls->updateFromExotel(
            $call,
            $this->exotel->getCallDetails($callSid)
        );
    }

    /** POST|GET /api/webhooks/exotel/status */
    public function statusWebhook(ExotelStatusWebhookRequest $request)
    {
        $payload = $request->all();

        $call = $this->calls->findFromWebhook($payload)
            ?? $this->calls->createFromWebhook($payload);

        $this->calls->updateFromExotel($call, $payload);

        return response()->json([
            'ok' => true,
        ]);
    }

    /** GET /api/calls/stats */
    public function stats()
    {
        try {
            $response = $this->exotel->getCallList();

            $this->calls->syncFromExotel(
                $response['calls'] ?? []
            );
        } catch (Throwable $e) {
            Log::warning('Exotel sync failed, serving local stats', [
                'error' => $e->getMessage(),
            ]);
        }

        return response()->json(
            $this->calls->stats()
        );
    }

    private function refreshExotelCalls(): array
    {
        if (! Cache::add(
            'exotel:calls-synced',
            true,
            now()->addSeconds(10)
        )) {
            return [
                'reported_total' => null,
                'fetched' => 0,
                'synced' => 0,
                'sync_status' => 'skipped',
                'error' => null,
                'skipped' => true,
            ];
        }

        try {
            $callList = $this->exotel->getCallList();

            $synced = $this->calls->syncFromExotel(
                $callList['calls'] ?? []
            );

            $this->enrichDetails();

            return [
                'reported_total' => $callList['metadata']['Total'] ?? null,
                'fetched' => count($callList['calls'] ?? []),
                'synced' => $synced,
                'sync_status' => 'completed',
                'error' => null,
            ];
        } catch (Throwable $e) {
            Cache::forget('exotel:calls-synced');

            Log::error('Could not fetch calls from Exotel', [
                'error' => $e->getMessage(),
            ]);

            return [
                'reported_total' => null,
                'fetched' => 0,
                'synced' => 0,
                'sync_status' => 'failed',
                'error' => $this->exotelFailureMessage($e),
            ];
        }
    }

    private function exotelFailureMessage(Throwable $exception): string
    {
        if ($exception instanceof \Illuminate\Http\Client\ConnectionException) {
            return 'Could not connect to Exotel. Check the network and Exotel API endpoint.';
        }

        if (preg_match('/HTTP (\d{3})/', $exception->getMessage(), $matches) === 1) {
            $status = (int) $matches[1];

            return match ($status) {
                401, 403 => "Exotel rejected the request (HTTP {$status}). Check the API key, token, and account SID.",
                404 => 'Exotel API endpoint was not found (HTTP 404). Check the account SID and subdomain.',
                default => "Exotel request failed with HTTP {$status}.",
            };
        }

        if (str_starts_with($exception->getMessage(), 'Exotel configuration is missing ')) {
            return $exception->getMessage();
        }

        return 'Exotel sync failed unexpectedly. Check the backend log for details.';
    }

    private function enrichDetails(): void
    {
        Call::query()
            ->whereHas('latestLog', function (Builder $query) {
                $query->where('status', 'completed')
                    ->whereNotNull('call_sid')
                    ->whereNull('conversation_duration');
            })
            ->with('latestLog')
            ->latest('id')
            ->limit(8)
            ->get()
            ->each(function (Call $call) {
                try {
                    $callSid = $call->latestLog?->call_sid;

                    if (! $callSid) {
                        return;
                    }

                    $this->calls->updateFromExotel(
                        $call,
                        $this->exotel->getCallDetails($callSid)
                    );
                } catch (Throwable $e) {
                    Log::warning('Call details fetch failed', [
                        'call' => $call->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            });
    }

    private function paginatedResponse(
        LengthAwarePaginator $paginator,
        array $exotel
    ): JsonResponse {
        return response()->json(
            $paginator->toArray() + [
                'exotel' => $exotel,
            ]
        );
    }
}
