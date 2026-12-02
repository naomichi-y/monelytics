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

class ActivityCategoryController extends \App\Http\Controllers\Controller {
    private $activity_category;

    /**
     * @see BaseController::__construct()
     */
    public function __construct(Services\ActivityCategoryService $activity_category)
    {
        parent::__construct();

        $this->activity_category = $activity_category;
    }

    /**
     * 大項目リストを表示する。
     */
    public function index()
    {
        $user_id = Auth::id();

        $data = [];
        $data['variable_categories'] = $this->activity_category->findAll($user_id, Models\ActivityCategory::COST_TYPE_VARIABLE);
        $data['constant_categories'] = $this->activity_category->findAll($user_id, Models\ActivityCategory::COST_TYPE_CONSTANT);

        return View::make('settings/activity_category/index', $data);
    }

    /**
     * 大項目の並び順を更新する。
     */
    public function sort()
    {
        $user_id = Auth::id();
        // ids は未送信になりうる。PHP 8 では sizeof(null) が TypeError。
        $ids = Request::input('ids', []);
        $j = sizeof($ids);

        for ($i = 0; $i < $j; $i++) {
            $this->activity_category->updateSortOrder($user_id, $ids[$i], $i + 1);
        }

        return Redirect::to('settings/activityCategory');
    }

    /**
     * 小項目を新規入力する。
     */
    public function create()
    {
        return View::make('settings/activity_category/create');
    }

    /**
     * 小項目を新規登録する。
     */
    public function store()
    {
        $fields = Request::only(
            'category_name',
            'content',
            'cost_type',
            'balance_type'
        );

        $data = [];
        $errors = [];

        if ($this->activity_category->create(Auth::id(), $fields, $errors)) {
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
        $activity_category = $this->activity_category->find(Auth::id(), $id);

        // 他人の id や存在しない id では null が返る。そのまま下で
        // cost_type を読むと 500 になる。小項目の側は findOrFail で 404。
        if ($activity_category === null) {
            abort(404);
        }

        $data = [];
        $data['id'] = $id;
        $data['activity_category'] = $activity_category;

        if ($activity_category->cost_type == Models\ActivityCategory::COST_TYPE_VARIABLE) {
            $data['cost_type_variable'] = true;
            $data['cost_type_constant'] = false;

        } else {
            $data['cost_type_variable'] = false;
            $data['cost_type_constant'] = true;
        }

        if ($activity_category->balance_type == Models\ActivityCategory::BALANCE_TYPE_INCOME) {
            $data['balance_type_income'] = true;
            $data['balance_type_expense'] = false;

        } else {
            $data['balance_type_income'] = false;
            $data['balance_type_expense'] = true;
        }

        return View::make('settings/activity_category/edit', $data);
    }

    /**
     * 小項目を更新する。
     */
    public function update($id)
    {
        $fields = Request::only(
            'category_name',
            'content',
            'cost_type',
            'balance_type'
        );

        $data = [];
        $errors = [];

        if ($this->activity_category->update($id, Auth::id(), $fields, $errors)) {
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
        $this->activity_category->delete(Auth::id(), $id);

        return Redirect::back()
            ->with('success', Lang::get('validation.custom.delete_success'));
    }
}
