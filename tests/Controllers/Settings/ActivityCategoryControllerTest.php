<?php
namespace Tests\Controllers\Settings;

use App\Models\ActivityCategory;
use Tests\TestCase;

class ActivityCategoryControllerTest extends TestCase {
    private $activity_category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->activity_category = new ActivityCategory;
    }

    public function testIndex()
    {
        $this->assertUserOnlyContent('GET', '/settings/activityCategory');
    }

    public function testSort()
    {
        $this->login();
        $request_id_orders = $this->activity_category
            ->where('balance_type', '=', ActivityCategory::BALANCE_TYPE_EXPENSE)
            ->pluck('id')
            ->all();
        rsort($request_id_orders);

        $params = [
            'ids' => $request_id_orders
        ];
        $this->call(
            'POST',
            '/settings/activityCategory/sort',
            $params
        );
        $this->assertRedirectedTo('/settings/activityCategory');

        $result_id_orders = $this->activity_category
            ->where('balance_type', '=', ActivityCategory::BALANCE_TYPE_EXPENSE)
            ->orderBy('sort_order')
            ->pluck('id')
            ->all();

        $this->assertEquals($result_id_orders, $request_id_orders);
    }

    public function testCreate()
    {
        $this->assertUserOnlyContent('GET', '/settings/activityCategory/create');
    }

    public function testStore()
    {
        $this->login();
        $params = [
            'category_name' => 'test',
            'cost_type' => ActivityCategory::COST_TYPE_VARIABLE,
            'balance_type' => ActivityCategory::BALANCE_TYPE_EXPENSE
        ];

        $default_count = $this->activity_category->all()->count();
        $this->assertValidAjaxResponse('POST', '/settings/activityCategory', $params);
        $this->assertEquals($this->activity_category->all()->count(), $default_count + 1);
    }

    /**
     * 失敗の側。モーダルは result と errors を読んでメッセージを出す。
     */
    public function testStoreReportsValidationErrors()
    {
        $this->login();

        $default_count = $this->activity_category->all()->count();
        $this->assertInvalidAjaxResponse('POST', '/settings/activityCategory', [
            'category_name' => '',
            'cost_type' => ActivityCategory::COST_TYPE_VARIABLE,
            'balance_type' => ActivityCategory::BALANCE_TYPE_EXPENSE
        ]);
        $this->assertEquals($this->activity_category->all()->count(), $default_count);
    }

    /**
     * 区分に定数以外の値を入れさせない。保存できてしまうと、その大項目は
     * 一覧に出ないので消すことも直すこともできず、小項目の画面と月別集計が
     * 開けなくなる。
     */
    public function testStoreRejectsUnknownTypes()
    {
        $this->login();
        $default_count = $this->activity_category->all()->count();

        $this->assertInvalidAjaxResponse('POST', '/settings/activityCategory', [
            'category_name' => 'test',
            'cost_type' => 3,
            'balance_type' => ActivityCategory::BALANCE_TYPE_EXPENSE
        ]);
        $this->assertInvalidAjaxResponse('POST', '/settings/activityCategory', [
            'category_name' => 'test',
            'cost_type' => ActivityCategory::COST_TYPE_VARIABLE,
            'balance_type' => 'abc'
        ]);

        $this->assertEquals($this->activity_category->all()->count(), $default_count);
    }

    /**
     * 存在しない大項目の編集画面は 404。以前は null の cost_type を読んで
     * 500 になっていた。
     */
    public function testEditOfMissingCategoryIsNotFound()
    {
        $this->login();
        $this->call('GET', '/settings/activityCategory/999999/edit')->assertNotFound();
    }

    public function testEdit()
    {
        $this->assertUserOnlyContent('GET', '/settings/activityCategory/1/edit');
    }

    public function testUpdate()
    {
        $this->login();
        $params = $this->activity_category->find(1)->toArray();
        $params['category_name'] = 'update';

        $this->assertValidAjaxResponse(
            'PUT',
            '/settings/activityCategory/1',
            $params
        );
        $this->assertEquals($this->activity_category->find(1)->category_name, 'update');
    }

    public function testDestroy()
    {

        $this->login();
        $this->call(
            'DELETE',
            '/settings/activityCategory/1',
            [],
            [],
            [],
            ['HTTP_REFERER' => 'http://localhost/settings/activityCategory']
        );
        $this->assertRedirectedTo('/settings/activityCategory');
        $this->assertEquals($this->activity_category->find(1), null);
    }
}
