<?php

namespace Tests\Feature;

use App\Services\AiService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class AiServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.gemini.api_key' => 'test-gemini-key',
            'services.gemini.model' => 'gemini-2.5-flash',
            'services.tavily.api_key' => '',
        ]);
    }

    private function service(): AiService
    {
        return app(AiService::class);
    }

    public function test_gemini_answer_is_returned_and_the_key_never_appears_in_the_url(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['text' => 'jawaban ai']]],
                    'finishReason' => 'STOP',
                ]],
            ]),
        ]);

        $result = $this->service()->chat('Apa itu wanprestasi?');

        $this->assertFalse($result['fallback']);
        $this->assertSame('jawaban ai', $result['answer']);

        Http::assertSent(function ($request) {
            return str_starts_with(
                $request->url(),
                'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent'
            )
                && ! str_contains($request->url(), 'test-gemini-key')
                && $request->hasHeader('x-goog-api-key', 'test-gemini-key');
        });

        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'openrouter.ai'));
    }

    public function test_provider_error_statuses_fall_back(): void
    {
        foreach ([400, 401, 403, 429, 500, 503] as $status) {
            Http::fake([
                'generativelanguage.googleapis.com/*' => Http::response([
                    'error' => ['status' => 'FAILED', 'message' => 'provider error'],
                ], $status),
            ]);

            $result = $this->service()->chat('Apa itu wanprestasi?');

            $this->assertTrue($result['fallback'], "HTTP {$status} should fall back");
            $this->assertNotSame('', $result['answer']);
        }
    }

    public function test_connection_timeout_falls_back_and_redacts_the_key(): void
    {
        Log::spy();

        Http::fake([
            'generativelanguage.googleapis.com/*' => function () {
                throw new ConnectionException(
                    'cURL error 28: Operation timed out after 45001 milliseconds '
                    . 'for https://generativelanguage.googleapis.com/v1beta/models/x:generateContent?key=test-gemini-key'
                );
            },
        ]);

        $result = $this->service()->chat('Apa itu wanprestasi?');

        $this->assertTrue($result['fallback']);

        Log::shouldHaveReceived('error')
            ->once()
            ->withArgs(function (string $message, array $context) {
                return $message === 'Gemini request failed.'
                    && $context['exception'] === ConnectionException::class
                    && ! str_contains($context['message'], 'test-gemini-key')
                    && str_contains($context['message'], '[redacted]');
            });
    }

    public function test_invalid_or_empty_responses_fall_back(): void
    {
        $payloads = [
            'no candidates' => ['candidates' => []],
            'blocked by safety' => ['candidates' => [['finishReason' => 'SAFETY']]],
            'empty text' => ['candidates' => [['content' => ['parts' => [['text' => '']]]]]],
        ];

        foreach ($payloads as $case => $payload) {
            Http::fake(['generativelanguage.googleapis.com/*' => Http::response($payload)]);

            $result = $this->service()->chat('Apa itu wanprestasi?');

            $this->assertTrue($result['fallback'], $case);
        }
    }

    public function test_missing_api_key_does_not_call_any_provider(): void
    {
        config(['services.gemini.api_key' => '', 'services.tavily.api_key' => '']);
        Http::fake();

        $result = $this->service()->chat('Apa itu wanprestasi?');

        $this->assertTrue($result['fallback']);
        Http::assertNothingSent();
    }

    public function test_tavily_answers_directly_when_gemini_is_unavailable(): void
    {
        config([
            'services.gemini.api_key' => '',
            'services.tavily.api_key' => 'tvly-test-key',
        ]);

        Http::fake([
            'api.tavily.com/search' => Http::response([
                'answer' => 'Pasal 1320 KUHPerdata mengatur 4 syarat sah perjanjian.',
                'results' => [
                    [
                        'title' => 'Syarat Sah Perjanjian - Hukumonline',
                        'url' => 'https://www.hukumonline.com/klinik/syarat-sah-perjanjian',
                        'content' => 'Empat syarat sah perjanjian menurut Pasal 1320 KUHPerdata.',
                    ],
                ],
            ]),
        ]);

        $result = $this->service()->chat('Syarat sah perjanjian Pasal 1320 KUHPerdata');

        $this->assertFalse($result['fallback']);
        $this->assertStringContainsString('Pasal 1320 KUHPerdata', $result['answer']);
        $this->assertStringContainsString('https://www.hukumonline.com/klinik/syarat-sah-perjanjian', $result['answer']);

        Http::assertSent(fn ($request) => $request->url() === 'https://api.tavily.com/search'
            && $request->hasHeader('Authorization', 'Bearer tvly-test-key'));
    }

    public function test_hybrid_injects_tavily_context_into_gemini_and_falls_back_to_tavily_on_gemini_error(): void
    {
        config([
            'services.gemini.api_key' => 'test-gemini-key',
            'services.tavily.api_key' => 'tvly-test-key',
        ]);

        Http::fake([
            'api.tavily.com/search' => Http::response([
                'answer' => 'Ringkasan Tavily untuk Pasal 1320.',
                'results' => [
                    [
                        'title' => 'KUHPerdata Pasal 1320',
                        'url' => 'https://peraturan.bpk.go.id/pasal-1320',
                        'content' => 'Kesepakatan, kecakapan, hal tertentu, sebab halal.',
                    ],
                ],
            ]),
            'generativelanguage.googleapis.com/*' => Http::response(['error' => ['message' => 'quota exceeded']], 429),
        ]);

        $result = $this->service()->chat('Syarat sah perjanjian');

        $this->assertFalse($result['fallback']);
        $this->assertStringContainsString('Ringkasan Tavily untuk Pasal 1320.', $result['answer']);
        $this->assertCount(1, $result['sources']);
    }

    public function test_clearly_off_topic_coding_question_is_refused_without_calling_providers(): void
    {
        config([
            'services.gemini.api_key' => 'test-gemini-key',
            'services.tavily.api_key' => 'tvly-test-key',
        ]);
        Http::fake();

        $result = $this->service()->chat('apa perbedaan let dan cons di javascript');

        $this->assertFalse($result['fallback']);
        $this->assertSame('out_of_scope', $result['topic']);
        $this->assertSame([], $result['sources']);
        $this->assertStringContainsString('hukum', strtolower($result['answer']));
        Http::assertNothingSent();
    }

    public function test_tech_question_with_legal_context_is_allowed(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['text' => 'Program komputer dilindungi UU No. 28 Tahun 2014 tentang Hak Cipta.']]],
                    'finishReason' => 'STOP',
                ]],
            ]),
        ]);

        $result = $this->service()->chat('Bagaimana perlindungan hak cipta kode javascript di Indonesia?');

        $this->assertFalse($result['fallback']);
        $this->assertNotSame('out_of_scope', $result['topic']);
        $this->assertStringContainsString('Hak Cipta', $result['answer']);
    }

    public function test_gemini_out_of_scope_tag_is_stripped_and_tavily_sources_are_omitted(): void
    {
        config([
            'services.gemini.api_key' => 'test-gemini-key',
            'services.tavily.api_key' => 'tvly-test-key',
        ]);

        Http::fake([
            'api.tavily.com/search' => Http::response([
                'answer' => 'Kucing anggora perlu disisir setiap hari.',
                'results' => [[
                    'title' => 'Cara Merawat Kucing',
                    'url' => 'https://example.com/kucing',
                    'content' => 'Tips merawat bulu kucing.',
                ]],
            ]),
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['text' => '[OUT_OF_SCOPE] Maaf, saya hanya membantu pertanyaan seputar hukum Indonesia.']]],
                    'finishReason' => 'STOP',
                ]],
            ]),
        ]);

        $result = $this->service()->chat('Bagaimana cara merawat kucing anggora?');

        $this->assertFalse($result['fallback']);
        $this->assertSame('out_of_scope', $result['topic']);
        $this->assertSame([], $result['sources']);
        $this->assertStringNotContainsString('[OUT_OF_SCOPE]', $result['answer']);
        $this->assertStringNotContainsString('example.com/kucing', $result['answer']);
    }

    public function test_tavily_fallback_refuses_non_legal_results_when_gemini_fails(): void
    {
        config([
            'services.gemini.api_key' => 'test-gemini-key',
            'services.tavily.api_key' => 'tvly-test-key',
        ]);

        Http::fake([
            'api.tavily.com/search' => Http::response([
                'answer' => 'Argentina menjuarai Piala Dunia 2022.',
                'results' => [[
                    'title' => 'World Cup 2022 Winner',
                    'url' => 'https://sports.example.com/world-cup',
                    'content' => 'Argentina beat France in penalties.',
                ]],
            ]),
            'generativelanguage.googleapis.com/*' => Http::response(['error' => ['message' => 'not found']], 404),
        ]);

        $result = $this->service()->chat('Siapa pemenang piala dunia 2022?');

        $this->assertFalse($result['fallback']);
        $this->assertSame('out_of_scope', $result['topic']);
        $this->assertSame([], $result['sources']);
        $this->assertStringNotContainsString('Argentina', $result['answer']);
    }
}
