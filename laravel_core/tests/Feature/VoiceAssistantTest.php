<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class VoiceAssistantTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'http://localhost']);
        url()->forceRootUrl('http://localhost');
    }

    public function test_tool_endpoint_rejects_disallowed_tool_names(): void
    {
        $response = $this->postJson('/api/v1/voice/tool', [
            'name' => 'delete_all_reservations',
            'args' => [],
        ]);

        $response->assertStatus(400)
            ->assertJson([
                'success' => false,
            ]);
    }

    public function test_tool_endpoint_validates_required_name(): void
    {
        $response = $this->postJson('/api/v1/voice/tool', [
            'args' => [],
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['name']);
    }

    public function test_lookup_verified_booking_requires_otp(): void
    {
        $response = $this->postJson('/api/v1/voice/tool', [
            'name' => 'lookup_verified_booking',
            'args' => [],
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('result.verified', false)
            ->assertJsonPath('result.requires_otp', true);
    }

    public function test_cancellation_policy_tool_returns_exact_deadline(): void
    {
        $checkIn = now()->addDays(14)->toDateString();
        $checkOut = now()->addDays(16)->toDateString();

        $response = $this->postJson('/api/v1/voice/tool', [
            'name' => 'get_cancellation_policy',
            'args' => [
                'check_in'  => $checkIn,
                'check_out' => $checkOut,
            ],
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('result.success', true)
            ->assertJsonPath('result.nights', 2)
            ->assertJsonPath('result.refund_percentage_if_cancelled_now', 100);
    }

    public function test_transcript_endpoint_masks_email_and_phone_pii(): void
    {
        $response = $this->postJson('/api/v1/voice/transcript', [
            'role'     => 'user',
            'text'     => 'Please send updates to maria.santos@example.com or 09171234567',
            'language' => 'English',
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true);

        $masked = (string) $response->json('masked_content');
        $this->assertStringNotContainsString('maria.santos@example.com', $masked);
        $this->assertStringNotContainsString('09171234567', $masked);
    }

    public function test_transcript_endpoint_rejects_invalid_role(): void
    {
        $response = $this->postJson('/api/v1/voice/transcript', [
            'role' => 'admin_override',
            'text' => 'hello',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['role']);
    }

    public function test_end_session_endpoint_returns_success(): void
    {
        $response = $this->postJson('/api/v1/voice/session/end', []);

        $response->assertOk()
            ->assertJson(['success' => true]);
    }

    public function test_permissions_policy_allows_same_origin_microphone(): void
    {
        $response = $this->postJson('/api/v1/voice/session/end', []);

        $this->assertStringContainsString(
            'microphone=(self)',
            (string) $response->headers->get('Permissions-Policy')
        );
    }

    public function test_transcribe_endpoint_converts_audio_to_editable_text(): void
    {
        config(['services.gemini.api_key' => 'test-key-never-exposed']);

        Http::fake([
            'generativelanguage.googleapis.com/v1beta/interactions' => Http::response([
                'status'      => 'completed',
                'output_text' => 'How much is the Beach Villa for two nights?',
            ], 200),
        ]);

        $dummyAudio = base64_encode(str_repeat('A', 400));
        $response = $this->postJson('/api/v1/voice/transcribe', [
            'audio_base64' => $dummyAudio,
            'mime_type'    => 'audio/webm;codecs=opus',
            'language'     => 'English',
        ]);

        $response->assertOk()
            ->assertJson([
                'success' => true,
                'text'    => 'How much is the Beach Villa for two nights?',
                'model'   => 'gemini-3.5-transcribe',
            ]);
    }

    public function test_transcribe_endpoint_rejects_unsupported_mime(): void
    {
        config(['services.gemini.api_key' => 'test-key-never-exposed']);

        $response = $this->postJson('/api/v1/voice/transcribe', [
            'audio_base64' => base64_encode(str_repeat('A', 400)),
            'mime_type'    => 'application/pdf',
        ]);

        $response->assertStatus(400)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'invalid_mime');
    }
}
