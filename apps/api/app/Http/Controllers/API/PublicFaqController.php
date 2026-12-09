<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\API\Public\PublicFaqRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Mews\Purifier\Facades\Purifier;

final class PublicFaqController extends Controller
{
    public function index(PublicFaqRequest $request): JsonResponse
    {
        $locale = $request->header('app-locale', $request->header('Accept-Language', 'en'));
        $isBangla = str_starts_with(strtolower((string) $locale), 'bn');
        $faqs = DB::table('faqs')
            ->where('status', true)
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->limit(100)
            ->get(['public_id', 'question', 'question_bn', 'answer', 'answer_bn'])
            ->map(static function (object $faq) use ($isBangla): array {
                return [
                    'id' => $faq->public_id,
                    'question' => $isBangla && filled($faq->question_bn) ? $faq->question_bn : $faq->question,
                    'answer' => Purifier::clean($isBangla && filled($faq->answer_bn) ? $faq->answer_bn : $faq->answer),
                ];
            })
            ->values();

        return response()->json(['status' => true, 'data' => $faqs]);
    }
}
