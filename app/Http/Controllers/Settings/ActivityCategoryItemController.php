<?php
namespace App\Http\Controllers\Settings;

use Auth;
use Request;
use Lang;
use Redirect;
use Session;
use View;

use App\Services;
use App\Models;

class ActivityCategoryItemController extends \App\Http\Controllers\Controller {
    private $activity_category;
    private $activity_categor_group;

    /**
     * @see BaseController::__construct()
     */
    public function __construct(Services\ActivityCategoryService $activity_category, Services\ActivityCategoryItemService $activity_category_item)
    {
        parent::__construct();

        $this->activity_category = $activity_category;
        $this->activity_category_item = $activity_category_item;
    }

    /**
     * 小項目リストを表示する。
     */
    public function index()
    {
        $user_id = Auth::id();
        $activity_category_id = Request::input('activity_category_id');

        $data = [];
        $data['activity_category_list'] = $this->activity_category->getCategoryList($user_id, true);
        $data['activity_category_items'] = [];

        if ($activity_category_id) {
            $data['activity_category_items'] = $this->activity_category_item->findAll($user_id, $activity_category_id);
        }

        return View::make('settings/activity_category_item/index', $data);
    }

    /**
     * 小項目の並び順を更新する。
     */
    public function sort()
    {
        $user_id = Auth::id();
        // ids は未送信になりうる。PHP 8 では sizeof(null) が TypeError。
        $ids = Request::input('ids', []);
        $j = sizeof($ids);

        for ($i = 0; $i < $j; $i++) {
            $this->activity_category_item->updateSortOrder($user_id, $ids[$i], $i + 1);
        }

        return Redirect::to('settings/activityCategoryItem');
    }

    /**
     * 小項目を新規入力する。
     */
    public function create()
    {
        $data = [];
        $data['category_list'] = $this->activity_category->getCategoryList(Auth::id(), true);

        return View::make('settings/activity_category_item/create', $data);
    }

    /**
     * 小項目を新規登録する。
     */
    public function store()
    {
        $fields = Request::only(
            'activity_category_id',
            'item_name',
            'content',
            'credit_flag'
        );

        $data = [];
        $errors = [];

        if ($this->activity_category_item->create(Auth::id(), $fields, $errors)) {
            $data['result'] = true;

            Session::flash('success', Lang::get('validation.custom.create_success'));

        } else {
            $data['result'] = false;
            $data['errors'] = $errors;
        }

        return response()->json($data);
    }

    /**
     * 小項目を編集する。
     */
    public function edit($id)
    {
        $user_id = Auth::id();
        $activity_category_item = $this->activity_category_item->find($user_id, $id);

        $data = [];
        $data['id'] = $id;
        $data['category_list'] = $this->activity_category->getCategoryList($user_id, true);
        $data['activity_category_item'] = $activity_category_item;

        if ($activity_category_item->credit_flag == Models\Activity::CREDIT_FLAG_USE) {
            $data['credit_flag'] = true;
        } else {
            $data['credit_flag'] = false;
        }

        return View::make('settings/activity_category_item/edit', $data);
    }

    /**
     * 小項目を更新する。
     */
    public function update($id)
    {
        $data = [];
        $errors = [];

        $fields = Request::only(
            'activity_category_id',
            'item_name',
            'content',
            'credit_flag'
        );
        $fields['user_id'] = Auth::id();

        if ($this->activity_category_item->update($id, $fields, $errors)) {
            $data['result'] = true;

        } else {
            $data['result'] = false;
            $data['errors'] = $errors;
        }

        return response()->json($data);
    }

    /**
     * 小項目を削除する。
     */
    public function destroy($id)
    {
        $this->activity_category_item->delete(Auth::id(), $id);

        return Redirect::back()
            ->with('success', Lang::get('validation.custom.delete_success'));
    }
}
