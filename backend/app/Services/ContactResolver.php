<?php

namespace App\Services;

use App\Models\Contact;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The one place that turns a WhatsApp sender into a User and keeps the address-book
 * Contact for it. Used by webhook ingestion (WhatsAppMessageService) and by the dashboard
 * send path (WhatsAppMessageController::store, where the sender is always "me").
 */
class ContactResolver
{
    public function __construct(private readonly WebSocketService $webSocketService)
    {
    }

    /**
     * "me" is the logged-in dashboard user. Otherwise: an existing user with this phone/JID;
     * for LIDs, groups and other non-phone ids the user mapped via chat_user.whatsapp_id, else a
     * "Temporary User"; for a valid phone number a new "WhatsApp User".
     */
    public function resolveUser(string $sender): User
    {
        if ($sender === 'me') {
            $user = auth()->user();
            if (!$user) {
                throw new \InvalidArgumentException("No authenticated user found for sender 'me'");
            }

            return $user;
        }

        $user = User::where('phone', $sender)->first();
        if ($user) {
            return $user;
        }

        if (!self::isValidPhoneNumber($sender)) {
            Log::channel('whatsapp')->warning('Invalid phone number detected, using mapping approach', [
                'phone' => $sender,
            ]);

            // e.g. 150599471509579@lid -> the user whose chat_user row carries this WhatsApp id
            $mapping = DB::table('chat_user')->where('whatsapp_id', $sender)->first();
            if ($mapping && ($mapped = User::find($mapping->user_id))) {
                Log::channel('whatsapp')->info('Found mapped user for invalid phone', [
                    'phone' => $sender,
                    'mapped_user_id' => $mapped->id,
                ]);

                return $mapped;
            }

            try {
                $user = $this->createUser($sender, 'Temporary User');
                Log::channel('whatsapp')->info('Created temporary user for invalid phone', [
                    'user_id' => $user->id,
                    'phone' => $sender,
                ]);

                return $user;
            } catch (\Exception $e) {
                Log::channel('whatsapp')->error('Failed to create temporary user', [
                    'phone' => $sender,
                    'error' => $e->getMessage(),
                ]);
                throw new \InvalidArgumentException("Invalid phone number: {$sender}");
            }
        }

        try {
            $user = $this->createUser($sender, 'WhatsApp User');
            Log::channel('whatsapp')->info('Created new user', ['user_id' => $user->id, 'phone' => $sender]);

            return $user;
        } catch (\Exception $e) {
            Log::channel('whatsapp')->error('Failed to create user', [
                'phone' => $sender,
                'error' => $e->getMessage(),
            ]);

            // created concurrently by another worker?
            return User::where('phone', $sender)->first() ?? throw $e;
        }
    }

    /**
     * Address-book entry of the app user for this phone/JID: created as "Unbekannter Benutzer N"
     * (renamed in the dashboard later), otherwise only picture and bio are refreshed. Broadcasts
     * contact.updated on any change. Never throws.
     */
    public function upsertContact(string $phone, ?string $profilePictureUrl = null, ?string $bio = null): void
    {
        try {
            $appUser = User::getFirstUser();
            if (!$appUser) {
                Log::channel('whatsapp')->warning('Cannot create/update contact: no app user found');

                return;
            }

            $contact = Contact::where('user_id', $appUser->id)->where('phone', $phone)->first();

            if ($contact) {
                $updates = [];
                if (!empty($profilePictureUrl) && $contact->profile_picture_url !== $profilePictureUrl) {
                    $updates['profile_picture_url'] = $profilePictureUrl;
                }
                if (!empty($bio) && $contact->bio !== $bio) {
                    $updates['bio'] = $bio;
                }
                if ($updates) {
                    $contact->update($updates);
                    Log::channel('whatsapp')->info('Updated existing contact profile info', [
                        'contact_id' => $contact->id,
                        'updated_fields' => array_keys($updates),
                    ]);
                    $this->webSocketService->contactUpdated($contact);
                }

                return;
            }

            $count = Contact::where('user_id', $appUser->id)->count();
            $contact = Contact::create(array_filter([
                'user_id' => $appUser->id,
                'phone' => $phone,
                'name' => 'Unbekannter Benutzer ' . ($count + 1),
                'profile_picture_url' => $profilePictureUrl ?: null,
                'bio' => $bio ?: null,
            ], fn ($v) => $v !== null));

            Log::channel('whatsapp')->info('Created new contact with profile info', [
                'contact_id' => $contact->id,
                'phone' => $phone,
                'has_picture' => !empty($profilePictureUrl),
                'has_bio' => !empty($bio),
            ]);
            $this->webSocketService->contactUpdated($contact);
        } catch (\Throwable $e) {
            Log::channel('whatsapp')->error('Failed to create/update contact', [
                'error' => $e->getMessage(),
                'sender' => $phone,
            ]);
        }
    }

    /**
     * 7-15 digits and not a LID or group JID.
     */
    public static function isValidPhoneNumber(string $phone): bool
    {
        if (str_contains($phone, '@lid') || str_contains($phone, '@g.us')) {
            return false;
        }
        $digits = preg_replace('/\D/', '', preg_replace('/@.*$/', '', $phone));

        return strlen($digits) >= 7 && strlen($digits) <= 15;
    }

    private function createUser(string $phone, string $name): User
    {
        return User::create([
            'name' => $name,
            'password' => bcrypt(Str::random(16)),
            'phone' => $phone,
            'status' => 'offline',
            'last_seen_at' => now(),
        ]);
    }
}
