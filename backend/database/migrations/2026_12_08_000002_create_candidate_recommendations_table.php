<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('candidate_recommendations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_id')->constrained('jobs')->cascadeOnDelete();
            $table->foreignId('candidate_id')->constrained('candidate_profiles')->cascadeOnDelete();
            $table->decimal('match_score', 5, 2);
            $table->text('match_reason')->nullable();
            $table->json('matching_details')->nullable();
            $table->string('status', 30)->default('suggested');
            $table->timestamp('recommended_at')->nullable();
            $table->timestamps();

            $table->unique(['job_id', 'candidate_id']);
            $table->index('job_id');
            $table->index('candidate_id');
            $table->index(['job_id', 'match_score']);
            $table->index(['candidate_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('candidate_recommendations');
    }
};
