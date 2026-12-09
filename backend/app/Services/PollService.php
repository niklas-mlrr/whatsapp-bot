<?php

namespace App\Services;

use App\DataTransferObjects\WhatsAppMessageData;
use App\Models\PollVote;
use App\Models\User;
use App\Models\WhatsAppMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Poll votes from both directions. Counts live in metadata.poll_vote_counts (keyed by option
 * index as string), individual votes in poll_votes; every change is pushed as poll.updated.
 *
 * - Dashboard vote (POST /api/messages/{id}/vote): counted locally, then sent to WhatsApp.
 * - WhatsApp vote (poll_update webhook): votes are encrypted in the update, so the aggregated
 *   result is fetched from the receiver and replaces the local counts and vote rows.
 */
class PollService
{
    public function __construct(
        private readonly ReceiverClient $receiver,
        private readonly WebSocketService $webSocketService,
        private readonly ContactResolver $contacts,
    ) {
    }

    /** {"0": 0, "1": 0, ...} for the poll's options. */
    public static function initialVoteCounts(?array $pollData): array
    {
        $counts = [];
        foreach (array_keys($pollData['options'] ?? []) as $index) {
            $counts[strval($index)] = 0;
        }

        return $counts;
    }

    /**
     * One vote per user: a new vote, or a moved one. The option index is validated by the caller.
     */
    public function recordDashboardVote(WhatsAppMessage $poll, User $user, int $optionIndex): void
    {
        $options = $poll->metadata['poll_data']['options'] ?? [];
        $voteCounts = $poll->metadata['poll_vote_counts'] ?? [];

        // older polls stored the counts as a list
        if (is_array($voteCounts) && array_keys($voteCounts) === range(0, count($voteCounts) - 1)) {
            $asObject = [];
            foreach ($voteCounts as $index => $count) {
                $asObject[strval($index)] = $count ?: 0;
            }
            $voteCounts = $asObject;
        }
        foreach (array_keys($options) as $index) {
            $voteCounts[strval($index)] ??= 0;
        }

        $existing = PollVote::where('message_id', $poll->id)->where('user_id', $user->id)->first();
        if ($existing) {
            $old = strval($existing->option_index);
            if (isset($voteCounts[$old]) && $voteCounts[$old] > 0) {
                $voteCounts[$old]--;
            }
            $existing->update(['option_index' => $optionIndex, 'voted_at' => now()]);
        } else {
            PollVote::create([
                'message_id' => $poll->id,
                'user_id' => $user->id,
                'option_index' => $optionIndex,
                'voted_at' => now(),
            ]);
        }
        $voteCounts[strval($optionIndex)] = ($voteCounts[strval($optionIndex)] ?? 0) + 1;

        $metadata = $poll->metadata;
        $metadata['poll_vote_counts'] = $voteCounts;
        $poll->update(['metadata' => $metadata]);
        $poll->load('pollVotes');

        $this->webSocketService->messageUpdated($poll);
        $this->sendVoteToWhatsApp($poll, $optionIndex);
    }

    /**
     * poll_update webhook: find the poll (by WhatsApp id, else the newest poll in the chat),
     * replace its votes with the receiver's aggregate and push the result.
     */
    public function handleUpdateFromWhatsApp(WhatsAppMessageData $data): void
    {
        Log::channel('whatsapp')->info('Poll update received', [
            'poll_message_id' => $data->pollMessageId,
            'sender' => $data->sender,
        ]);

        $poll = $data->pollMessageId
            ? WhatsAppMessage::where('metadata->message_id', $data->pollMessageId)->first()
            : null;

        if (!$poll || $poll->type !== 'poll') {
            Log::channel('whatsapp')->warning('Poll not found for update, trying to find recent poll', [
                'poll_message_id' => $data->pollMessageId,
                'chat' => $data->chat,
            ]);
            $poll = WhatsAppMessage::where('chat_id', $data->chat_id)
                ->where('type', 'poll')
                ->orderBy('created_at', 'desc')
                ->first();
        }

        if (!$poll || $poll->type !== 'poll') {
            Log::channel('whatsapp')->warning('No poll found for update', [
                'poll_message_id' => $data->pollMessageId,
                'chat_id' => $data->chat_id,
            ]);

            return;
        }

        try {
            $chatJid = $poll->chat->metadata['whatsapp_id'] ?? $poll->chat;
            $pollMessageId = $poll->metadata['message_id'] ?? null;

            if ($chatJid && $pollMessageId) {
                // getAggregateVotesInPollMessage in the receiver decrypts and aggregates
                $response = $this->receiver->post('get-poll-votes', [
                    'chatJid' => $chatJid,
                    'pollMessageId' => $pollMessageId,
                ]);

                if ($response->successful()) {
                    $votes = $response->json()['votes'] ?? [];
                    Log::channel('whatsapp')->info('Fetched poll votes from WhatsApp', [
                        'poll_id' => $poll->id,
                        'vote_count' => count($votes),
                    ]);
                    $this->applyAggregatedVotes($poll, $votes);
                } else {
                    Log::channel('whatsapp')->warning('Failed to fetch poll votes from WhatsApp', [
                        'poll_id' => $poll->id,
                        'status' => $response->status(),
                        'body' => $response->body(),
                    ]);
                }
            }
        } catch (\Exception $e) {
            Log::channel('whatsapp')->error('Error fetching poll votes from WhatsApp', [
                'error' => $e->getMessage(),
                'poll_id' => $poll->id,
            ]);
        }

        $this->webSocketService->messageUpdated($poll);
    }

    private function sendVoteToWhatsApp(WhatsAppMessage $poll, int $optionIndex): void
    {
        try {
            $chatJid = $poll->chat->metadata['whatsapp_id'] ?? $poll->chat;
            $pollMessageId = $poll->metadata['message_id'] ?? null;

            if (!$chatJid || !$pollMessageId) {
                Log::warning('Cannot send poll vote to WhatsApp: missing chat JID or poll message ID', [
                    'message_id' => $poll->id,
                    'has_chat_jid' => !empty($chatJid),
                    'has_poll_message_id' => !empty($pollMessageId),
                ]);

                return;
            }

            $response = $this->receiver->post('send-poll-vote', [
                'chatJid' => $chatJid,
                'pollMessageId' => $pollMessageId,
                'selectedOptions' => [$optionIndex],
            ]);

            if ($response->successful()) {
                Log::info('Poll vote sent to WhatsApp successfully', [
                    'message_id' => $poll->id,
                    'option_index' => $optionIndex,
                ]);
            } else {
                Log::warning('Failed to send poll vote to WhatsApp', [
                    'message_id' => $poll->id,
                    'status' => $response->status(),
                    'response' => $response->body(),
                ]);
            }
        } catch (\Exception $e) {
            // the local vote stands even if WhatsApp is unreachable
            Log::error('Error sending poll vote to WhatsApp', [
                'error' => $e->getMessage(),
                'message_id' => $poll->id,
            ]);
        }
    }

    /**
     * Replace counts and vote rows with the receiver's aggregate:
     * [{voterJid, selectedOptions: [index, ...]}, ...].
     */
    private function applyAggregatedVotes(WhatsAppMessage $poll, array $votes): void
    {
        try {
            $voteCounts = self::initialVoteCounts($poll->metadata['poll_data'] ?? []);
            if (!$voteCounts) {
                Log::channel('whatsapp')->warning('Poll has no options', ['poll_id' => $poll->id]);

                return;
            }

            foreach ($votes as $vote) {
                foreach ($vote['selectedOptions'] ?? [] as $optionIndex) {
                    if (isset($voteCounts[strval($optionIndex)])) {
                        $voteCounts[strval($optionIndex)]++;
                    }
                }
            }

            // all or nothing: a failing row must not leave a half-replaced vote set
            DB::transaction(function () use ($poll, $votes, $voteCounts) {
                $metadata = $poll->metadata;
                $metadata['poll_vote_counts'] = $voteCounts;
                $poll->update(['metadata' => $metadata]);

                PollVote::where('message_id', $poll->id)->delete();

                foreach ($votes as $vote) {
                    $voterJid = $vote['voterJid'] ?? null;
                    if (!$voterJid) {
                        continue;
                    }

                    // same resolution as message senders (was a bare insert without password)
                    $voter = $this->contacts->resolveUser($voterJid);

                    foreach (array_unique($vote['selectedOptions'] ?? []) as $optionIndex) {
                        PollVote::create([
                            'message_id' => $poll->id,
                            'user_id' => $voter->id,
                            'option_index' => $optionIndex,
                            'voted_at' => now(),
                        ]);
                    }
                }
            });

            $poll->load('pollVotes');

            Log::channel('whatsapp')->info('Updated poll vote counts', [
                'poll_id' => $poll->id,
                'vote_counts' => $voteCounts,
                'total_voters' => count($votes),
            ]);
        } catch (\Exception $e) {
            Log::channel('whatsapp')->error('Error updating poll vote counts', [
                'error' => $e->getMessage(),
                'poll_id' => $poll->id,
            ]);
        }
    }
}
