<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Multiple-choice polls: a voter can hold one row per selected option. The old unique key
 * (message_id, user_id) made every further option of the same voter fail. The new index is
 * added first: on MySQL the message_id foreign key needs an index that starts with it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('poll_votes', function (Blueprint $table) {
            $table->unique(['message_id', 'user_id', 'option_index'], 'poll_votes_message_user_option_unique');
        });
        Schema::table('poll_votes', function (Blueprint $table) {
            $table->dropUnique(['message_id', 'user_id']);
        });
    }

    public function down(): void
    {
        // Only possible while no voter has more than one row per poll.
        Schema::table('poll_votes', function (Blueprint $table) {
            $table->unique(['message_id', 'user_id']);
        });
        Schema::table('poll_votes', function (Blueprint $table) {
            $table->dropUnique('poll_votes_message_user_option_unique');
        });
    }
};
