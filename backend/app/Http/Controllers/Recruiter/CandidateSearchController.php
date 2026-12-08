<?php

namespace App\Http\Controllers\Recruiter;

use App\Http\Controllers\Controller;
use App\Models\CandidateProfile;
use App\Models\Job;
use App\Models\Resume;
use App\Services\CandidateRecommendationService;
use App\Services\CandidateSearchability;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CandidateSearchController extends Controller
{
    public function index(
        Request $request,
        CandidateRecommendationService $recommendations,
    ): View {
        $data = $request->validate([
            'job_id' => ['nullable', 'integer', Rule::exists('jobs', 'id')->where(fn ($query) => $query
                ->where('created_by', $request->user()->id)
                ->where('status', Job::STATUS_APPROVED)
                ->where(fn ($query) => $query->whereNull('deadline')->orWhereDate('deadline', '>=', today())))],
            'position' => ['nullable', 'string', 'max:150'],
            'location' => ['nullable', 'string', 'max:150'],
            'experience_min' => ['nullable', 'numeric', 'min:0', 'max:80'],
            'salary_min' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'salary_max' => ['nullable', 'numeric', 'min:0', 'max:999999999999', 'gte:salary_min'],
        ]);

        $jobs = $request->user()->createdJobs()
            ->published()
            ->with(['skills', 'industry.parent'])
            ->latest('published_at')
            ->get([
                'id', 'company_id', 'created_by', 'industry_id', 'title', 'description',
                'requirements', 'benefits', 'employment_type', 'workplace_type',
                'location', 'salary_min', 'salary_max', 'salary_currency',
                'experience_years', 'status', 'published_at', 'deadline',
            ]);

        $manualPosition = trim((string) ($data['position'] ?? ''));
        $hasManualCriteria = collect($data)->except('job_id')->contains(fn ($value) => $value !== null && $value !== '');
        $selectedJob = isset($data['job_id']) ? $jobs->firstWhere('id', (int) $data['job_id']) : null;
        $filters = [
            'job_id' => $selectedJob?->id ?? '',
            'position' => $manualPosition !== '' ? $manualPosition : ($selectedJob?->title ?? ''),
            'location' => trim((string) ($data['location'] ?? '')) ?: ($selectedJob?->location ?? ''),
            'experience_min' => $data['experience_min'] ?? $selectedJob?->experience_years,
            'salary_min' => $data['salary_min'] ?? $selectedJob?->salary_min,
            'salary_max' => $data['salary_max'] ?? $selectedJob?->salary_max,
        ];
        $hasCriteria = $hasManualCriteria || $jobs->isNotEmpty();

        $result = $recommendations->recommend($jobs, $selectedJob, $filters, $manualPosition);
        $rankedCandidates = $result['candidates'];
        $aiAvailable = $result['aiAvailable'];

        $perPage = 12;
        $page = LengthAwarePaginator::resolveCurrentPage();
        $candidates = new LengthAwarePaginator(
            $rankedCandidates->forPage($page, $perPage)->values(),
            $rankedCandidates->count(),
            $perPage,
            $page,
            ['path' => $request->url(), 'query' => $request->query()],
        );

        return view('recruiter.candidates.index', compact(
            'candidates',
            'jobs',
            'selectedJob',
            'filters',
            'hasCriteria',
            'aiAvailable',
        ));
    }

    public function show(Request $request, CandidateProfile $candidate, CandidateSearchability $searchability): View
    {
        $candidate = $this->visibleCandidate($candidate, $searchability);
        $candidate->load([
            'user',
            'skills',
            'educations' => fn ($query) => $query->orderByDesc('start_date'),
            'experiences' => fn ($query) => $query->orderByDesc('start_date'),
            'resumes' => fn ($query) => $query->where('is_default', true)->latest(),
        ]);

        return view('recruiter.candidates.show', compact('candidate'));
    }

    public function viewResume(
        Request $request,
        CandidateProfile $candidate,
        Resume $resume,
        CandidateSearchability $searchability,
    ): StreamedResponse {
        $candidate = $this->visibleCandidate($candidate, $searchability);
        $this->assertResumeBelongsToCandidate($candidate, $resume);
        $filename = $this->resumeFilename($resume);
        abort_unless(strtolower(pathinfo($filename, PATHINFO_EXTENSION)) === 'pdf', 404);

        return Storage::disk($this->resumeDisk($resume))->response($resume->file_path, $filename, [
            'Content-Type' => 'application/pdf',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'SAMEORIGIN',
        ]);
    }

    public function downloadResume(
        Request $request,
        CandidateProfile $candidate,
        Resume $resume,
        CandidateSearchability $searchability,
    ): StreamedResponse {
        $candidate = $this->visibleCandidate($candidate, $searchability);
        $this->assertResumeBelongsToCandidate($candidate, $resume);

        return Storage::disk($this->resumeDisk($resume))->download($resume->file_path, $this->resumeFilename($resume), [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function visibleCandidate(CandidateProfile $candidate, CandidateSearchability $searchability): CandidateProfile
    {
        abort_unless(
            $searchability->isEnabled((int) $candidate->id)
                && $candidate->user()->where('status', 'active')->exists(),
            404,
        );

        return $candidate;
    }

    private function assertResumeBelongsToCandidate(CandidateProfile $candidate, Resume $resume): void
    {
        abort_unless((int) $resume->candidate_id === (int) $candidate->id && $resume->is_default, 404);
    }

    private function resumeDisk(Resume $resume): string
    {
        $path = $resume->file_path;
        abort_unless(
            is_string($path)
                && $path !== ''
                && ! preg_match('#^(?:[A-Za-z]:|[/\\\\])#', $path)
                && ! preg_match('#(^|[/\\\\])\.\.([/\\\\]|$)#', $path),
            404,
        );

        foreach (array_unique([config('filesystems.default'), 'local', 'public']) as $disk) {
            if (Storage::disk($disk)->exists($path)) {
                return $disk;
            }
        }

        abort(404);
    }

    private function resumeFilename(Resume $resume): string
    {
        $filename = basename(str_replace('\\', '/', $resume->original_filename ?: $resume->file_path));

        return $filename !== '' ? $filename : 'CV.pdf';
    }
}
