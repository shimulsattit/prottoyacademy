<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\JobCategory;
use App\Models\Question;
use Illuminate\Http\Request;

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
     * Attach `total_questions` (active questions in the category and all
     * of its descendants) to each category in $categories.
     *
     * Same semantics as Category::totalQuestionsCount(), but computed with
     * two grouped queries instead of one query per category, so a list of
     * 68 sub-categories does not trigger hundreds of queries.
     * Questions linked only through a job category (category_id NULL) are
     * not counted here; they are counted on the job category itself.
     */
    protected function attachCategoryQuestionCounts($categories): void
    {
        $direct = Question::where('status', 1)
            ->whereNotNull('category_id')
            ->selectRaw('category_id, COUNT(*) as total')
            ->groupBy('category_id')
            ->pluck('total', 'category_id');

        // parent_id map for every category, to resolve descendants.
        $parents = Category::select('id', 'parent_id')->get()
            ->pluck('parent_id', 'id');

        $memo = [];

        $descendantTotal = function ($id) use (&$descendantTotal, &$memo, $parents, $direct) {
            if (isset($memo[$id])) {
                return $memo[$id];
            }
            $total = (int) ($direct[$id] ?? 0);
            foreach ($parents as $childId => $parentId) {
                if ($parentId == $id) {
                    $total += $descendantTotal($childId);
                }
            }
            return $memo[$id] = $total;
        };

        foreach ($categories as $category) {
            $category->setAttribute(
                'total_questions',
                $descendantTotal($category->id)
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
        $counts = Question::where('status', 1)
            ->whereNotNull('job_category_id')
            ->selectRaw('job_category_id, COUNT(*) as total')
            ->groupBy('job_category_id')
            ->pluck('total', 'job_category_id');

        foreach ($jobCategories as $job) {
            $job->setAttribute(
                'total_questions',
                (int) ($counts[$job->id] ?? 0)
            );
        }
    }
}
