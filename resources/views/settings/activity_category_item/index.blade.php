@extends('layouts.master')

@section('title')
小項目
@stop

@section('include_header')
    {!! Html::versionedStyle('assets/css/responsive_table.css') !!}
    {!! Html::versionedScript('assets/js/responsive_table.js') !!}
    <script>
        $(function() {
            $("table").responsiveTable();

            $("#search_activity_category_id").change(function() {
                $("#search-form").submit();
            });

            // 小項目の登録押下
            $("#open_create").click(function() {
                $.get("/settings/activityCategoryItem/create",
                    {
                        activity_category_id: $("#search_activity_category_id").val()
                    },
                    function(data) {
                        showModal(data);
                    }
                );
            });

            // テーブル行のソートを有効化
            $("#sortable").sortable({
                stop: function() {
                    var ids = [];

                    $("[name='sortable_ids[]']").each(function() {
                        ids.push(this.value);
                    });

                    $.post("/settings/activityCategoryItem/sort",
                        {
                            ids: ids
                        }
                    );
                }
            });

            $("#sortable").disableSelection();

            // 編集押下
            $(".open_edit").click(function() {
                var row = $(".open_edit").index(this);
                var id = $("#sortable tr:eq(" + row + ")").attr("data-id");

                $.get("/settings/activityCategoryItem/" + id + "/edit",
                    {},
                    function(data) {
                        showModal(data);
                    }
                );
            });
        });
    </script>
@stop

@section('function')
    <div class="row">
        <div class="row g-2 align-items-center form-group-adjust">
            <div class="col-md-8">
                {!! Form::open(['url' => 'settings/activityCategoryItem', 'method' => 'get', 'id' => 'search-form']) !!}
                    {!! Form::select('activity_category_id', $activity_category_list, Html::requestValue('activity_category_id'), ['class' => 'form-select', 'id' => 'search_activity_category_id']) !!}
             {!! Form::close() !!}
            </div>
            <div class="col-md-4">
                <a class="btn btn-info btn-sm" id="open_create">小項目の登録</a>
            </div>
        </div>
    </div>
@stop

@section('content')
    @include('layouts/delete_modal', ['action' => 'settings/activityCategoryItem'])

    @if (sizeof($activity_category_items))
        <table class="table table-striped table-hover">
            <colgroup>
                <col style="width: 20%" />
                <col style="width: 40%" />
                <col style="width: 5%" />
                <col style="width: 15%" />
                <col style="width: 5%" />
                <col style="width: 15%" />
            </colgroup>
            <thead>
                <tr>
                    <th class="text-center">小項目名</th>
                    <th class="text-center">用途</th>
                    <th class="text-center"><span class="bi bi-credit-card"></span></th>
                    <th class="text-center">登録日時</th>
                    <th class="text-center d-none d-md-table-cell">表示順序</th>
                    <th class="text-center">操作</th>
                </tr>
            </thead>
            <tbody id="sortable">
                @foreach ($activity_category_items as $activity_category_item)
                    <tr data-id="{{$activity_category_item->id}}">
                        <td>{{{$activity_category_item->item_name}}}</td>
                        {{-- e() で逃がした後に nl2br を掛けているので、{{ }} でもう一度
                             逃がさない。二重に逃がすと改行が「<br />」という文字で出る。 --}}
                        <td>{!! nl2br(e($activity_category_item->content)) !!}</td>
                        <td class="text-center">
                            @if ($activity_category_item->credit_flag)
                                <span class="bi bi-check-lg"></span>
                            @endif
                        </td>
                        <td class="text-center">{{Html::datetime($activity_category_item->create_date)}}</td>
                        <td class="text-center sort-col d-none d-md-table-cell"><i class="bi bi-arrow-down-up"></i></td>
                        <td class="text-center">
                            {!! Form::hidden('sortable_ids[]', $activity_category_item->id) !!}
                            {!! Form::button('編集', ['class' => 'btn btn-primary open_edit']) !!}
                            {!! Form::button('削除', ['class' => 'btn btn-secondary open_delete', 'data-bs-toggle' => 'modal', 'data-bs-target' => '#delete-modal']) !!}
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @elseif (!Request::has('activity_category_id'))
        <p>大項目を選択して下さい。</p>
    @else
        <p>データがありません。</p>
    @endif
@stop
