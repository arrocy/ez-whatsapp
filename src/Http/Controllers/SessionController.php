<?php

namespace Arrocy\Whatsapp\Http\Controllers;

use App\Http\Controllers\Controller;
use Arrocy\AiBot\Models\AiBot;
use Arrocy\Order\Models\Order;
use Arrocy\Order\OrderServiceProvider;
use Arrocy\Product\Models\Product;
use Arrocy\Whatsapp\Models\Session;
use Arrocy\Whatsapp\Services\ApiClient;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use RuntimeException;

class SessionController extends Controller
{
    public function index(Request $request, ApiClient $client): View
    {
        \Helper::checkEnJson([base_path('arrocy/ez-whatsapp/src'), base_path('arrocy/ez-whatsapp/resources')], 'ez-whatsapp');
        \Helper::checkBrowserLang($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '');

        $accessToken = setting('access_token');
        $sessions = [];

        if (is_string($accessToken) && $accessToken !== '') {
            try {
                $sessionsFromApi = $client->getSessions();
                $sessions = [];
                $invalidSessionCount = 0;

                foreach ($sessionsFromApi as $session) {
                    if (! is_array($session)
                        || ! is_string($session['id'] ?? null)
                        || $session['id'] === '') {
                        $invalidSessionCount++;

                        continue;
                    }

                    $sessions[] = $session;
                }

                if ($invalidSessionCount > 0) {
                    Log::warning('The Node API returned WhatsApp sessions without a valid ID.', [
                        'count' => $invalidSessionCount,
                    ]);
                }

                if ($request->user()->role === 'admin') {
                    $dbSessionIds = Session::pluck('id')->all();

                    foreach ($sessions as $session) {
                        if (in_array($session['id'], $dbSessionIds, true)) {
                            continue;
                        }

                        Session::updateOrCreate(
                            ['id' => $session['id']],
                            ['user_id' => $request->user()->getAuthIdentifier()],
                        );
                    }
                } else {
                    $userSessionIds = Session::query()
                        ->where('user_id', $request->user()->getAuthIdentifier())
                        ->pluck('id')
                        ->all();

                    $sessions = array_values(array_filter(
                        $sessions,
                        static fn (array $session): bool => in_array($session['id'], $userSessionIds, true),
                    ));
                }
            } catch (ConnectionException|RequestException $exception) {
                Log::warning('Unable to load WhatsApp sessions from the Node API.', [
                    'exception' => $exception::class,
                ]);

                return view('whatsapp::session.index', compact('accessToken', 'sessions'))
                    ->withErrors(['node' => $this->apiErrorMessage($exception)]);
            }
        }

        return view('whatsapp::session.index', compact('accessToken', 'sessions'));
    }

    public function store(Request $request, ApiClient $client): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'min:3', 'max:50', 'regex:/^[a-zA-Z0-9-]+$/'],
        ]);

        try {
            $userId = $request->user()->getAuthIdentifier();

            if (class_exists(OrderServiceProvider::class)) {
                $maxSessions = $this->maxSessionsForUser($userId);

                if (! $this->hasSessionCapacity($userId, $maxSessions, $client)) {
                    return back()->withErrors([
                        'session_limit' => __('You have reached the maximum number of WhatsApp sessions allowed by your current plan.'),
                    ]);
                }
            }

            $session = $client->createSession($validated);
        } catch (ConnectionException|RequestException $exception) {
            return $this->redirectWithNodeError($exception);
        }

        if (! isset($session['id']) || ! is_string($session['id'])) {
            throw new RuntimeException('The Node API did not return a session ID.');
        }

        $this->syncSession($session, $request->user()->getAuthIdentifier());

        return to_route('whatsapp.session.show', $session['id'])
            ->with('success', __('Session created. Scan its QR code to connect WhatsApp.'));
    }

    public function show(Request $request, string $sessionId, ApiClient $client): View|RedirectResponse
    {
        try {
            $userId = $request->user()->getAuthIdentifier();
            $session = $client->session($sessionId);
            $dbSession = Session::query()->where('id', $sessionId)->where('user_id', $userId)->findOrFail($sessionId);
        } catch (ConnectionException|RequestException $exception) {
            return $this->redirectWithNodeError($exception);
        }

        $qrCode = ($session['status'] ?? null) === 'qr_ready' ? session('session_qr_code') : null;
        $qrError = null;

        if (($session['status'] ?? null) === 'qr_ready' && (! is_string($qrCode) || $qrCode === '')) {
            try {
                $qrResponse = $client->connectSession($sessionId);
                $qrCode = $qrResponse['qrCode'] ?? null;

                if (! is_string($qrCode) || $qrCode === '') {
                    throw new RuntimeException('The Node API did not return a QR code.');
                }
            } catch (ConnectionException|RequestException $exception) {
                Log::warning('Unable to load the WhatsApp session QR code.', [
                    'session_id' => $sessionId,
                    'exception' => $exception::class,
                ]);
                $qrError = $this->apiErrorMessage($exception);
            }
        }

        $aiBots = AiBot::query()
            ->where('user_id', $userId)
            ->orderBy('name')
            ->get(['name'])
            ->reject(static fn (AiBot $aiBot): bool => $aiBot->name === 'templates');

        return view('whatsapp::session.show', compact('session', 'qrCode', 'qrError', 'dbSession', 'aiBots'));
    }

    public function updateChatbot(Request $request, string $sessionId): RedirectResponse
    {
        $userId = $request->user()->getAuthIdentifier();
        $dbSession = Session::query()
            ->where('user_id', $userId)
            ->findOrFail($sessionId);
        $aiNames = AiBot::query()
            ->where('user_id', $userId)
            ->pluck('name')
            ->reject(static fn (string $name): bool => $name === 'templates')
            ->all();

        $validated = $request->validate([
            'chatbot' => ['present', 'nullable', 'string', Rule::in(array_merge(['templates'], $aiNames))],
        ]);

        $dbSession->update($validated);

        return to_route('whatsapp.session.show', $sessionId)
            ->with('success', __('Chatbot assignment updated.'));
    }

    public function connect(string $sessionId, ApiClient $client): RedirectResponse
    {
        try {
            $qrResponse = $client->connectSession($sessionId);
        } catch (ConnectionException|RequestException $exception) {
            return $this->redirectWithNodeError($exception);
        }

        $qrCode = $qrResponse['qrCode'] ?? null;

        if (! is_string($qrCode) || $qrCode === '') {
            throw new RuntimeException('The Node API did not return a QR code.');
        }

        return to_route('whatsapp.session.show', $sessionId)
            ->with('session_qr_code', $qrCode)
            ->with('success', __('QR code refreshed.'));
    }

    public function start(string $sessionId, ApiClient $client): RedirectResponse
    {
        try {
            $sessionData = $client->startSession($sessionId);
        } catch (ConnectionException|RequestException $exception) {
            return $this->redirectWithNodeError($exception);
        }

        return to_route('whatsapp.session.show', $sessionId)->with('success', __('Session started.'));
    }

    public function stop(string $sessionId, ApiClient $client): RedirectResponse
    {
        try {
            $sessionData = $client->stopSession($sessionId);
        } catch (ConnectionException|RequestException $exception) {
            return $this->redirectWithNodeError($exception);
        }

        return to_route('whatsapp.session.show', $sessionId)->with('success', __('Session stopped.'));
    }

    public function disconnect(string $sessionId, ApiClient $client): RedirectResponse
    {
        try {
            $sessionData = $client->disconnectSession($sessionId);
        } catch (ConnectionException|RequestException $exception) {
            return $this->redirectWithNodeError($exception);
        }

        return to_route('whatsapp.session.show', $sessionId)->with('success', __('WhatsApp session logged out.'));
    }

    public function destroy(string $sessionId, ApiClient $client): RedirectResponse
    {
        try {
            $client->deleteSession($sessionId);
        } catch (ConnectionException|RequestException $exception) {
            return $this->redirectWithNodeError($exception);
        }

        Session::query()->whereKey($sessionId)->delete();

        return to_route('whatsapp.session.index')->with('success', __('Session deleted.'));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function syncSession(array $data, int|string|null $userId = null): Session
    {
        $sessionId = $data['id'] ?? null;

        if (! is_string($sessionId) || $sessionId === '') {
            throw new RuntimeException('The Node API did not return a session ID.');
        }

        $dbSession = Session::query()->find($sessionId);
        $attributes = [];

        if ($dbSession === null) {
            if ($userId === null) {
                throw new RuntimeException('A user is required to persist a new WhatsApp session.');
            }

            $attributes['user_id'] = $userId;
        }

        return Session::query()->updateOrCreate(['id' => $sessionId], $attributes);
    }

    private function maxSessionsForUser(int|string|null $userId): int
    {
        $now = now();
        $activeOrder = null;
        $activeOrderEndsAt = null;

        foreach (Order::query()
            ->where('user_id', $userId)
            ->where('status', 'paid')
            ->get(['data']) as $order) {
            $endsAt = data_get($order->data, 'ends_at');

            if (! is_string($endsAt) || $endsAt === '') {
                continue;
            }

            $orderEndsAt = Carbon::parse($endsAt);

            if ($orderEndsAt->isAfter($now)
                && ($activeOrderEndsAt === null || $orderEndsAt->isAfter($activeOrderEndsAt))) {
                $activeOrder = $order;
                $activeOrderEndsAt = $orderEndsAt;
            }
        }

        if ($activeOrder !== null) {
            return $this->maxSessionsFromData($activeOrder->data);
        }

        $freeProduct = Product::query()->where('name', 'free')->first();

        if ($freeProduct === null) {
            throw new RuntimeException('The free product plan is not configured.');
        }

        return $this->maxSessionsFromData($freeProduct->data);
    }

    private function maxSessionsFromData(mixed $data): int
    {
        $maxSessions = filter_var(data_get($data, 'max_sessions'), FILTER_VALIDATE_INT);

        if ($maxSessions === false || $maxSessions < 0) {
            throw new RuntimeException('The current plan has an invalid max_sessions value.');
        }

        return $maxSessions;
    }

    private function hasSessionCapacity(
        int|string|null $userId,
        int $maxSessions,
        ApiClient $client,
    ): bool {
        $userSessions = Session::query()->where('user_id', $userId)->get();
        $sessionCount = $userSessions->count();

        if ($sessionCount <= $maxSessions) {
            return $sessionCount < $maxSessions;
        }

        $nodeSessionsById = collect($client->getSessions())->keyBy('id');
        $createdAtBySessionId = [];
        $staleSessions = [];

        foreach ($userSessions as $userSession) {
            $sessionId = (string) $userSession->getKey();
            $nodeSession = $nodeSessionsById->get($sessionId);

            if (! is_array($nodeSession)) {
                $staleSessions[] = $userSession;

                continue;
            }

            if ($maxSessions === 0) {
                continue;
            }

            $createdAt = $nodeSession['createdAt'] ?? $nodeSession['created_at'] ?? null;

            if (! is_string($createdAt) || $createdAt === '') {
                $nodeSession = $client->session($sessionId);
                $createdAt = $nodeSession['createdAt'] ?? $nodeSession['created_at'] ?? null;
            }

            if (! is_string($createdAt) || $createdAt === '') {
                throw new RuntimeException('The Node API did not return a creation date for a WhatsApp session.');
            }

            $createdAtBySessionId[$sessionId] = Carbon::parse($createdAt)->getTimestamp();
        }

        foreach ($staleSessions as $staleSession) {
            $staleSession->delete();
        }

        $sessionsToKeep = $userSessions
            ->reject(fn (Session $session): bool => in_array($session, $staleSessions, true))
            ->sortBy(fn (Session $session): int => $createdAtBySessionId[(string) $session->getKey()] ?? 0)
            ->take($maxSessions)
            ->modelKeys();

        foreach ($userSessions as $userSession) {
            if (in_array($userSession->getKey(), $sessionsToKeep, true)) {
                continue;
            }

            $sessionId = (string) $userSession->getKey();

            if ($nodeSessionsById->has($sessionId)) {
                $client->deleteSession($sessionId);
            }

            $userSession->delete();
        }

        return Session::query()->where('user_id', $userId)->count() < $maxSessions;
    }

    private function redirectWithNodeError(ConnectionException|RequestException $exception): RedirectResponse
    {
        Log::warning('Node API request failed.', [
            'status' => $exception instanceof RequestException ? $exception->response->status() : null,
            'exception' => $exception::class,
        ]);

        return back()->withErrors(['node' => $this->apiErrorMessage($exception)]);
    }

    private function apiErrorMessage(ConnectionException|RequestException $exception): string
    {
        if ($exception instanceof ConnectionException) {
            return __('Unable to connect to the Node API.');
        }

        $message = $exception->response->json('error') ?? $exception->response->json('message');

        return is_string($message) && $message !== ''
            ? $message
            : __('The Node API rejected the request.');
    }
}
