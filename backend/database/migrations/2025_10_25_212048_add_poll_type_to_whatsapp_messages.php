<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TYPES = ['text', 'image', 'video', 'audio', 'document', 'location', 'reaction'];

    /**
     * Run the migrations: allow 'poll' as message type.
     */
    public function up(): void
    {
        $this->setTypes([...self::TYPES, 'poll']);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $this->setTypes(self::TYPES);
    }

    /**
     * MySQL/MariaDB alter the ENUM in place (as this migration ran in production). Other drivers
     * (sqlite in the test suite) have no MODIFY; the schema builder rebuilds the column there.
     */
    private function setTypes(array $types): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $list = implode(', ', array_map(fn (string $t) => DB::getPdo()->quote($t), $types));
            DB::statement("ALTER TABLE whatsapp_messages MODIFY COLUMN type ENUM($list) NOT NULL DEFAULT 'text'");

            return;
        }

        Schema::table('whatsapp_messages', function (Blueprint $table) use ($types) {
            $table->enum('type', $types)->default('text')->change();
        });
    }
};
