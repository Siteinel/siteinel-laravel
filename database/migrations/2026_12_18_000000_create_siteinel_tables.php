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
        if (! $schema->hasTable('siteinel_state')) {
            $schema->create('siteinel_state', function (Blueprint $table): void {
                $table->string('key', 100)->primary();
                $table->longText('value');
            });
        }
        if (! $schema->hasTable('siteinel_ranges')) {
            $schema->create('siteinel_ranges', function (Blueprint $table): void {
                $table->id();
                $table->string('kind', 5);
                // The network in hexadecimal: 8 characters for IPv4, 32 for IPv6.
                $table->string('network', 32)->index();
                $table->unsignedSmallInteger('prefix');
                $table->text('entry');
            });
        }
        if (! $schema->hasTable('siteinel_activity')) {
            $schema->create('siteinel_activity', function (Blueprint $table): void {
                $table->date('day');
                $table->string('kind', 20);
                $table->unsignedBigInteger('count')->default(0);
                $table->primary(['day', 'kind']);
            });
        }
    }

    public function down(): void
    {
        foreach (['siteinel_state', 'siteinel_ranges', 'siteinel_activity'] as $table) {
            Schema::connection($this->getConnection())->dropIfExists($table);
        }
    }
};
