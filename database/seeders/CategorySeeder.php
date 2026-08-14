<?php

namespace Database\Seeders;

use App\Models\Category;
use Illuminate\Database\Seeder;

/**
 * Major Persian expense/income categories (Decision 5; spec:
 * transaction-categorization). Idempotent — `updateOrCreate` by slug — so it is
 * safe to re-run on existing deployments. This seeded set is the closed
 * vocabulary the AI proposes from; adding a category is a new row here.
 */
class CategorySeeder extends Seeder
{
    public function run(): void
    {
        foreach (self::expenseCategories() as $slug => $name) {
            Category::updateOrCreate(
                ['slug' => $slug],
                ['name' => $name, 'kind' => 'expense'],
            );
        }

        foreach (self::incomeCategories() as $slug => $name) {
            Category::updateOrCreate(
                ['slug' => $slug],
                ['name' => $name, 'kind' => 'income'],
            );
        }
    }

    /**
     * @return array<string, string>  slug => Persian name
     */
    public static function expenseCategories(): array
    {
        return [
            'food' => 'خوراک',
            'transport' => 'حمل‌ونقل',
            'housing' => 'مسکن',
            'utilities' => 'قبض‌ها',
            'health' => 'سلامت و درمان',
            'shopping' => 'خرید و پوشاک',
            'entertainment' => 'سرگرمی',
            'education' => 'آموزش',
            'communication' => 'مخابرات و اینترنت',
            'gifts' => 'هدیه و کمک',
            'family' => 'خانواده',
            'other-expense' => 'متفرقه',
        ];
    }

    /**
     * @return array<string, string>  slug => Persian name
     */
    public static function incomeCategories(): array
    {
        return [
            'salary' => 'حقوق',
            'side-income' => 'درآمد جانبی',
            'business' => 'کسب‌وکار',
            'investment' => 'سرمایه‌گذاری',
            'gift-income' => 'هدیه دریافت‌شده',
            'other-income' => 'درآمد متفرقه',
        ];
    }
}
