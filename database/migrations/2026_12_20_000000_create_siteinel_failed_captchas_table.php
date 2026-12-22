<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('siteinel.connection');
    }

    public function up(): void
    {
        $schema = Schema::connection($this->getConnection());
        if (! $schema->hasTable('siteinel_failed_captchas')) {
            $schema->create('siteinel_failed_captchas', function (Blueprint $table): void {
                // An IPv4 address, or the /64 network of an IPv6 address.
                $table->string('address', 64)->primary();
                $table->string('ip', 45);
                $table->string('user_agent')->default('');
                $table->string('path')->default('');
                $table->text('failed'); // Times of the wrong answers that count.
                $table->unsignedBigInteger('last_failed_at');
                $table->unsignedBigInteger('until')->default(0)->index();
            });
        }
    }

    public function down(): void
    {
        Schema::connection($this->getConnection())->dropIfExists('siteinel_failed_captchas');
    }
};
