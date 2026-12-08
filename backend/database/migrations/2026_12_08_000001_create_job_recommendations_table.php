<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('job_recommendations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('candidate_id')->constrained('candidate_profiles')->cascadeOnDelete();
            $table->foreignId('job_id')->constrained('jobs')->cascadeOnDelete();
            $table->decimal('match_score', 5, 2)->nullable();
            $table->text('match_reason')->nullable();
            $table->string('status', 30)->default('suggested');
            $table->timestamp('recommended_at')->nullable();
            $table->timestamps();

            $table->unique(['candidate_id', 'job_id']);
            $table->index('candidate_id');
            $table->index('job_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('job_recommendations');
    }
};
