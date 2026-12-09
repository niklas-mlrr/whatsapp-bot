<?php

namespace Tests\Feature;

use App\Models\Chat;
use App\Models\Contact;
use App\Models\User;
use App\Services\ContactResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ContactResolverTest extends TestCase
{
    use RefreshDatabase;

    private ContactResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();
        config(['broadcasting.default' => 'null']);
        $this->resolver = app(ContactResolver::class);
    }

    public function test_me_is_the_logged_in_user(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user, 'sanctum');

        $this->assertTrue($this->resolver->resolveUser('me')->is($user));
    }

    public function test_me_without_login_throws(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("No authenticated user found for sender 'me'");

        $this->resolver->resolveUser('me');
    }

    public function test_existing_phone_is_reused_and_a_new_one_creates_a_whatsapp_user(): void
    {
        $existing = User::factory()->create(['phone' => '491701111111@s.whatsapp.net']);

        $this->assertTrue($this->resolver->resolveUser('491701111111@s.whatsapp.net')->is($existing));

        $new = $this->resolver->resolveUser('491702222222@s.whatsapp.net');
        $this->assertSame('WhatsApp User', $new->name);
        $this->assertSame('491702222222@s.whatsapp.net', $new->phone);
    }

    public function test_lid_uses_the_chat_user_mapping_or_creates_a_temporary_user(): void
    {
        $mapped = User::factory()->create(['phone' => '491703333333@s.whatsapp.net']);
        $chat = Chat::factory()->create();
        $chat->users()->attach($mapped->id, ['whatsapp_id' => '111111111111111@lid']);

        $this->assertTrue($this->resolver->resolveUser('111111111111111@lid')->is($mapped));

        $temp = $this->resolver->resolveUser('222222222222222@lid');
        $this->assertSame('Temporary User', $temp->name);
        $this->assertSame('222222222222222@lid', $temp->phone);
    }

    public function test_upsert_contact_creates_numbered_entry_then_refreshes_picture_and_bio_only(): void
    {
        $app = User::factory()->create(['name' => 'Admin']);

        $this->resolver->upsertContact('491701111111@s.whatsapp.net');
        $this->resolver->upsertContact('491702222222@s.whatsapp.net', 'https://pps.whatsapp.net/a.jpg', 'Hi');
        Contact::where('phone', '491702222222@s.whatsapp.net')->update(['name' => 'Bob']);
        $this->resolver->upsertContact('491702222222@s.whatsapp.net', 'https://pps.whatsapp.net/b.jpg', null);

        $contacts = Contact::orderBy('id')->get();
        $this->assertSame(['Unbekannter Benutzer 1', 'Bob'], $contacts->pluck('name')->all());
        $this->assertSame([$app->id, $app->id], $contacts->pluck('user_id')->all());
        $this->assertSame('https://pps.whatsapp.net/b.jpg', $contacts[1]->profile_picture_url);
        $this->assertSame('Hi', $contacts[1]->bio);
    }

    public function test_phone_validation(): void
    {
        $this->assertTrue(ContactResolver::isValidPhoneNumber('491701111111@s.whatsapp.net'));
        $this->assertFalse(ContactResolver::isValidPhoneNumber('150599471509579@lid'));
        $this->assertFalse(ContactResolver::isValidPhoneNumber('120363000000000001@g.us'));
        $this->assertFalse(ContactResolver::isValidPhoneNumber('12345'));
        $this->assertFalse(ContactResolver::isValidPhoneNumber('1234567890123456'));
    }
}
