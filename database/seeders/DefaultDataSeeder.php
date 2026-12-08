<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * The default rows some migrations insert when they create their table. A database built
 * from database/schema/mysql-schema.sql (tests) has the tables but not these rows, so
 * tests seed them here. Safe to run again: it only fills empty tables / missing keys.
 */
class DefaultDataSeeder extends Seeder
{
    public function run(): void
    {
        $now = now();
        $stamp = fn(array $row) => $row + ['created_at' => $now, 'updated_at' => $now];

        // 2026_10_23_100100: the 1-4 rating scale.
        DB::table('tbl_rating_values')->insertOrIgnore(array_map($stamp, [
            ['value' => 1, 'label_en' => 'Poor', 'label_ar' => 'ضعيف'],
            ['value' => 2, 'label_en' => 'Good', 'label_ar' => 'جيد'],
            ['value' => 3, 'label_en' => 'Very good', 'label_ar' => 'جيد جداً'],
            ['value' => 4, 'label_en' => 'Excellent', 'label_ar' => 'ممتاز'],
        ]));

        // 2026_10_23_100200 and 2026_12_08_100000: the starting rating questions.
        if (!DB::table('tbl_rating_questions')->exists()) {
            DB::table('tbl_rating_questions')->insert(array_map($stamp, [
                ['title_en' => 'Price', 'title_ar' => 'السعر', 'question_en' => 'How was the price?', 'question_ar' => 'كيف كان السعر؟', 'sort_order' => 1, 'is_active' => true],
                ['title_en' => 'Service', 'title_ar' => 'الخدمة', 'question_en' => 'How was the service?', 'question_ar' => 'كيف كانت الخدمة؟', 'sort_order' => 2, 'is_active' => true],
                ['title_en' => 'Installation quality', 'title_ar' => 'جودة التركيب', 'question_en' => 'How was the quality of the installation work?', 'question_ar' => 'كيف كانت جودة أعمال التركيب؟', 'sort_order' => 3, 'is_active' => true],
                ['title_en' => 'Equipment quality', 'title_ar' => 'جودة المعدات', 'question_en' => 'How was the quality of the panels, inverter and batteries?', 'question_ar' => 'كيف كانت جودة الألواح والمحول والبطاريات؟', 'sort_order' => 4, 'is_active' => true],
                ['title_en' => 'Timeliness', 'title_ar' => 'الالتزام بالمواعيد', 'question_en' => 'How well did the company keep to the agreed dates?', 'question_ar' => 'كيف كان التزام الشركة بالمواعيد المتفق عليها؟', 'sort_order' => 5, 'is_active' => true],
                ['title_en' => 'Communication', 'title_ar' => 'التواصل', 'question_en' => 'How was the communication with the company?', 'question_ar' => 'كيف كان التواصل مع الشركة؟', 'sort_order' => 6, 'is_active' => true],
            ]));
        }

        // 2026_10_23_100400: open quote requests allowed per customer.
        DB::table('tbl_settings')->insertOrIgnore($stamp(['key' => 'max_open_quotes', 'value' => '2']));

        // 2026_10_25_110000: the API servers the app can use.
        DB::table('tbl_api_endpoints')->insertOrIgnore(array_map($stamp, [
            ['name' => 'PRD', 'base_url' => 'https://sunxfinder.com/api/v1/customer', 'is_active' => true, 'is_online' => true],
            ['name' => 'DEV', 'base_url' => 'https://dev.sunxfinder.com/api/v1/customer', 'is_active' => false, 'is_online' => true],
        ]));

        // 2026_11_03_100000: the Home "featured companies" section, shown with companies.
        DB::table('tbl_home_sections')->insertOrIgnore($stamp(['key' => 'featured_companies', 'is_visible' => true, 'show_companies' => true]));
    }
}
