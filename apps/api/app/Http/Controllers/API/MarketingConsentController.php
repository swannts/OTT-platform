<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\MarketingConsentServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Marketing\ShowMarketingConsentRequest;
use App\Http\Requests\API\Marketing\UpdateMarketingConsentRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

class MarketingConsentController extends Controller
{
    public function __construct(
        private readonly MarketingConsentServiceInterface $service,
    ) {
    }

    public function show(ShowMarketingConsentRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->service->show($request->user())]);
    }

    public function update(UpdateMarketingConsentRequest $request): JsonResponse
    {
        $data = $request->validated();

        return response()->json([
            'data' => $this->service->update($request->user(), $data['channel'], (bool) $data['consented']),
        ]);
    }

    public function unsubscribePrompt(string $token): Response
    {
        $this->service->unsubscribePrompt($token);
        $action = e(route('marketing.unsubscribe', ['token' => $token]));

        return response(
            '<!doctype html><html><head><meta charset="utf-8"><title>Email preferences</title></head><body><main><h1>Email preferences</h1><p>Confirm that you want to stop marketing email.</p><form method="post" action="'.$action.'"><button type="submit">Unsubscribe</button></form></main></body></html>',
            200,
            ['Content-Type' => 'text/html; charset=UTF-8']
        );
    }

    public function unsubscribe(string $token): Response
    {
        $this->service->unsubscribe($token);

        return response(
            '<!doctype html><html><head><meta charset="utf-8"><title>Email preferences</title></head><body><main><h1>Email preferences updated</h1><p>You have been unsubscribed from marketing email.</p></main></body></html>',
            200,
            ['Content-Type' => 'text/html; charset=UTF-8']
        );
    }

    public function trackClick(string $token): RedirectResponse
    {
        return redirect()->away($this->service->trackClick($token));
    }

    public function trackOpen(string $token): Response
    {
        $this->service->trackOpen($token);

        return response(
            base64_decode('R0lGODlhAQABAAD/ACwAAAAAAQABAAACADs='),
            200,
            ['Content-Type' => 'image/gif', 'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0']
        );
    }
}
