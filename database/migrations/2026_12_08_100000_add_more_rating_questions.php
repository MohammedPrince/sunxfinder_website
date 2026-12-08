<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    /** More questions for the rating form, after Price (1) and Service (2). */
    private const QUESTIONS = [
        [
            'title_en' => 'Installation quality',
            'title_ar' => 'جودة التركيب',
            'question_en' => 'How was the quality of the installation work?',
            'question_ar' => 'كيف كانت جودة أعمال التركيب؟',
            'sort_order' => 3,
        ],
        [
            'title_en' => 'Equipment quality',
            'title_ar' => 'جودة المعدات',
            'question_en' => 'How was the quality of the panels, inverter and batteries?',
            'question_ar' => 'كيف كانت جودة الألواح والمحول والبطاريات؟',
            'sort_order' => 4,
        ],
        [
            'title_en' => 'Timeliness',
            'title_ar' => 'الالتزام بالمواعيد',
            'question_en' => 'How well did the company keep to the agreed dates?',
            'question_ar' => 'كيف كان التزام الشركة بالمواعيد المتفق عليها؟',
            'sort_order' => 5,
        ],
        [
            'title_en' => 'Communication',
            'title_ar' => 'التواصل',
            'question_en' => 'How was the communication with the company?',
            'question_ar' => 'كيف كان التواصل مع الشركة؟',
            'sort_order' => 6,
        ],
    ];

    public function up(): void
    {
        $now = now();

        foreach (self::QUESTIONS as $question) {
            // Skip any the admin already added by hand.
            $exists = DB::table('tbl_rating_questions')
                ->where('title_en', $question['title_en'])
                ->exists();

            if (!$exists) {
                DB::table('tbl_rating_questions')->insert($question + [
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        // Keep any question a customer has already answered.
        DB::table('tbl_rating_questions')
            ->whereIn('title_en', array_column(self::QUESTIONS, 'title_en'))
            ->whereNotIn('id', DB::table('tbl_rating_answers')->select('question_id'))
            ->delete();
    }
};
