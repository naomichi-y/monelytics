<?php
namespace Seeds\Test;

use Illuminate\Database\Seeder;

use DB;

use App\Models\Activity;
use App\Models\ActivityCategoryItem;

class ActivityTableSeeder extends Seeder {
    public function run()
    {
        DB::table('activities')->truncate();

        $activity_category_items = [];
        $activity_category_items[ActivityCategoryItem::CREDIT_FLAG_DISABLE] = [
            ActivityCategoryItemTableSeeder::TYPE_VARIABLE_EXPENSE_CREDIT_DISABLE,
            ActivityCategoryItemTableSeeder::TYPE_VARIABLE_INCOME_CREDIT_DISABLE,
            ActivityCategoryItemTableSeeder::TYPE_CONSTANT_EXPENSE_CREDIT_DISABLE,
            ActivityCategoryItemTableSeeder::TYPE_CONSTANT_INCOME_CREDIT_DISABLE
        ];
        $activity_category_items[ActivityCategoryItem::CREDIT_FLAG_ENABLE] = [
            ActivityCategoryItemTableSeeder::TYPE_VARIABLE_EXPENSE_CREDIT_ENABLE,
            ActivityCategoryItemTableSeeder::TYPE_VARIABLE_INCOME_CREDIT_ENABLE,
            ActivityCategoryItemTableSeeder::TYPE_CONSTANT_EXPENSE_CREDIT_ENABLE,
            ActivityCategoryItemTableSeeder::TYPE_CONSTANT_INCOME_CREDIT_ENABLE,
        ];

        // 収入は正、支出は負。アプリは保存の前に符号を揃える
        // (ActivityService::adjustSignAmount) ので、負の収入は実在しない。
        // 以前は全件 -1000 で、収入の小項目にも負の額が入っていた。
        $income_ids = [
            ActivityCategoryItemTableSeeder::TYPE_VARIABLE_INCOME_CREDIT_ENABLE,
            ActivityCategoryItemTableSeeder::TYPE_VARIABLE_INCOME_CREDIT_DISABLE,
            ActivityCategoryItemTableSeeder::TYPE_CONSTANT_INCOME_CREDIT_ENABLE,
            ActivityCategoryItemTableSeeder::TYPE_CONSTANT_INCOME_CREDIT_DISABLE
        ];

        foreach ($activity_category_items as $credit_flag => $activity_category_item_ids) {
            foreach ($activity_category_item_ids as $activity_category_item_id) {
                $activity = [
                    'id' => $activity_category_item_id,
                    'user_id' => 1,
                    'activity_date' => date('Y-m-d'),
                    'activity_category_item_id' => $activity_category_item_id,
                    'amount' => in_array($activity_category_item_id, $income_ids) ? 1000 : -1000,
                    'credit_flag' => $credit_flag,
                    'special_flag' => Activity::SPECIAL_FLAG_UNUSE
                ];

                Activity::create($activity);
            }
        }
    }
}
