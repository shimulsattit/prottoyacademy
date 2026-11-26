<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\JobCategory;
use App\Models\Question;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class ContentController extends Controller
{
    public function categories()
    {
        $categories = Category::whereNull('parent_id')
            ->where('status', 1)
            ->withCount('children')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        $this->attachCategoryQuestionCounts($categories);

        return response()->json([
            'status' => true,
            'categories' => $categories
        ]);
    }

    public function subCategories($id)
    {
        $category = Category::findOrFail($id);
        $children = Category::where('parent_id', $id)
            ->where('status', 1)
            ->withCount('children')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        $jobCategories = JobCategory::where('category_id', $id)
            ->where('status', 1)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        $this->attachCategoryQuestionCounts(collect([$category])->merge($children));
        $this->attachJobQuestionCounts($jobCategories);

        return response()->json([
            'status' => true,
            'category' => $category,
            'sub_categories' => $children,
            'job_categories' => $jobCategories
        ]);
    }

    public function jobCategoryDetails($slug)
    {
        $jobCategory = JobCategory::where('slug', $slug)->firstOrFail();

        $activeQuestions = $jobCategory->questions()->where('status', 1)->count();

        return response()->json([
            'status' => true,
            'job_category' => $jobCategory,
            'total_questions' => $activeQuestions,
            'duration' => $activeQuestions, // 1 min per question
            'total_marks' => $activeQuestions
        ]);
    }

    public function questions(Request $request)
    {
        $query = Question::with('options')->where('status', 1);

        if ($request->has('job_category_id')) {
            $query->where('job_category_id', $request->job_category_id);
        }

        if ($request->has('category_id')) {
            $query->where('category_id', $request->category_id);
        }

        // Stable, repeatable order (was ->latest(), i.e. newest first).
        // Exam shuffling in StudentExamController::start() is untouched.
        $questions = $query->orderBy('id')->paginate(20);

        return response()->json([
            'status' => true,
            'questions' => $questions
        ]);
    }

    /**
     * Active-question totals, cached for 10 minutes.
     *
     * ['categories' => [categoryId => total incl. descendants],
     *  'jobs'       => [jobCategoryId => total]]
     *
     * Same semantics as Category::totalQuestionsCount(). Computed with
     * two GROUP BY queries plus one O(n) bottom-up pass over the
     * category tree — no per-category queries and no recursive walk.
     * The cache is cleared whenever a question, category or job
     * category is saved/deleted (see the booted() hooks in those
     * models); worst case it goes stale for at most 10 minutes.
     * Questions linked only through a job category (category_id NULL)
     * are not counted on categories; they are counted on the job
     * category itself.
     */
    protected function questionCounts(): array
    {
        return Cache::remember(
            'content:question-counts:v1',
            600,
            function () {
                $direct = Question::where('status', 1)
                    ->whereNotNull('category_id')
                    ->selectRaw('category_id, COUNT(*) as total')
                    ->groupBy('category_id')
                    ->pluck('total', 'category_id');

                $jobCounts = Question::where('status', 1)
                    ->whereNotNull('job_category_id')
                    ->selectRaw('job_category_id, COUNT(*) as total')
                    ->groupBy('job_category_id')
                    ->pluck('total', 'job_category_id');

                // Children map: parentId => [childId, ...].
                $children = [];
                $allIds = [];
                foreach (
                    Category::select('id', 'parent_id')->get()
                    as $category
                ) {
                    $allIds[] = $category->id;
                    $children[$category->parent_id ?? 0][] = $category->id;
                }

                // Post-order traversal (children before parents) in a
                // single pass: visit every node once, O(n).
                $totals = [];
                foreach ($allIds as $id) {
                    $totals[$id] = (int) ($direct[$id] ?? 0);
                }
                $order = [];
                $stack = $children[0] ?? [];
                while (!empty($stack)) {
                    $id = array_pop($stack);
                    $order[] = $id;
                    foreach ($children[$id] ?? [] as $childId) {
                        $stack[] = $childId;
                    }
                }
                foreach (array_reverse($order) as $id) {
                    foreach ($children[$id] ?? [] as $childId) {
                        $totals[$id] += $totals[$childId] ?? 0;
                    }
                }
                // Categories unreachable from a null parent (orphan
                // parent_id) still get their own direct total above.
                foreach ($allIds as $id) {
                    if (!isset($totals[$id])) {
                        $totals[$id] = (int) ($direct[$id] ?? 0);
                    }
                }

                return [
                    'categories' => $totals,
                    'jobs' => $jobCounts->map(
                        fn ($total) => (int) $total
                    )->all(),
                ];
            }
        );
    }

    /**
     * Attach `total_questions` (active questions in the category and all
     * of its descendants) to each category in $categories.
     */
    protected function attachCategoryQuestionCounts($categories): void
    {
        $totals = $this->questionCounts()['categories'];
        foreach ($categories as $category) {
            $category->setAttribute(
                'total_questions',
                (int) ($totals[$category->id] ?? 0)
            );
        }
    }

    /**
     * Attach `total_questions` (active questions for the job category) to
     * each job category in $jobCategories. Same count as
     * jobCategoryDetails() returns, so the app can hide empty jobs.
     */
    protected function attachJobQuestionCounts($jobCategories): void
    {
        $totals = $this->questionCounts()['jobs'];
        foreach ($jobCategories as $job) {
            $job->setAttribute(
                'total_questions',
                (int) ($totals[$job->id] ?? 0)
            );
        }
    }
}
