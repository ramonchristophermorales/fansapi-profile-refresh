<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accounts', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->timestamps();
        });

        Schema::create('profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained();
            $table->string('username')->unique();
            $table->string('source')->default('live');

            // Profile data: only ever written from a validated response.
            $table->unsignedBigInteger('upstream_id')->nullable();
            $table->text('name')->nullable();
            $table->text('about')->nullable();
            $table->text('avatar_url')->nullable();
            $table->text('header_url')->nullable();
            $table->boolean('is_verified')->nullable();
            $table->timestampTz('join_date')->nullable();
            $table->text('location')->nullable();
            $table->text('website')->nullable();
            $table->decimal('subscribe_price', 8, 2)->nullable();
            $table->unsignedInteger('posts_count')->nullable();
            $table->unsignedInteger('photos_count')->nullable();
            $table->unsignedInteger('videos_count')->nullable();
            $table->unsignedInteger('streams_count')->nullable();
            $table->unsignedInteger('medias_count')->nullable();
            $table->bigInteger('likes')->nullable();
            $table->jsonb('raw_profile')->nullable();

            // Ordering: the upstream revision, or our own request sequence.
            $table->unsignedBigInteger('revision')->nullable();
            $table->string('revision_source')->nullable();
            $table->unsignedBigInteger('request_sequence')->default(0);

            // Refresh state, kept separate from the data.
            $table->timestampTz('last_attempted_at')->nullable();
            $table->timestampTz('last_succeeded_at')->nullable();
            $table->timestampTz('last_failed_at')->nullable();
            $table->string('last_failure_kind')->nullable();
            $table->string('last_failure_message')->nullable();
            $table->timestampTz('next_refresh_at')->nullable()->index();
            $table->timestamps();
        });

        DB::statement('ALTER TABLE profiles ADD CONSTRAINT profiles_likes_not_negative CHECK (likes >= 0)');

        Schema::create('refresh_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('profile_id')->constrained()->cascadeOnDelete();
            $table->foreignId('account_id');
            $table->string('job_id')->index();
            $table->unsignedInteger('queue_attempt');
            $table->string('outcome');
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->unsignedInteger('duration_ms');
            $table->timestampTz('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('refresh_attempts');
        Schema::dropIfExists('profiles');
        Schema::dropIfExists('accounts');
    }
};
