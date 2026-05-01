<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AIEntryParser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class AIEntryController extends Controller
{
    public function __construct(private AIEntryParser $parser)
    {
    }

    public function status(): JsonResponse
    {
        return response()->json(['enabled' => $this->parser->isConfigured()]);
    }

    public function parse(Request $request): JsonResponse
    {
        $request->validate([
            'text' => ['required', 'string', 'min:3', 'max:2000'],
        ]);

        if (! $this->parser->isConfigured()) {
            return response()->json([
                'message' => 'AI parsing is not configured. Set ANTHROPIC_API_KEY in your .env file.',
            ], 503);
        }

        try {
            $result = $this->parser->parse($request->string('text')->toString());
        } catch (Throwable $e) {
            Log::warning('AI parse failed', ['exception' => $e->getMessage()]);
            return response()->json([
                'message' => 'Could not parse the input. ' . $e->getMessage(),
            ], 500);
        }

        return response()->json(['data' => $result]);
    }
}
