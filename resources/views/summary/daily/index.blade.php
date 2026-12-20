@extends('layouts.master')

@section('title')
日別集計
@stop

@section('include_header')
    {!! Html::versionedStyle('assets/css/responsive_table.css') !!}
    {!! Html::versionedScript('assets/js/responsive_table.js') !!}
    <script>
        $(function() {
            $("#date_month").change(function() {
                $("#search_form").submit();
            });

            $("table").responsiveTable();

            {{-- モーダルへ渡すのは Condition が決めた値。リクエストを読み直して
                 date('Y-m') を既定にしていたころは、日付範囲で絞っている画面
                 (URL に date_month が無い) から開いても月指定が当月になり、
                 範囲で見ているのに月を選んでいるように見えていた。

                 場所で絞り込んでいるときは、その場所をキーワード欄に出す。
                 モーダルに location の欄は無いので、空のまま開くと何で絞られて
                 いるのかが画面から分からない。キーワードは場所と用途の部分一致
                 なので、そのまま検索すれば同じ場所は残る。 --}}
            @php
                $modal_keyword = strlen((string) $condition->keyword)
                    ? $condition->keyword
                    : $condition->location;
            @endphp

            // 詳細検索押下
            $("#open_condition").click(function() {
                $.get("/summary/daily/condition",
                    {
                        date_month: {!! Html::encodeJsValue($condition->date_month) !!},
                        begin_date: {!! Html::encodeJsValue($condition->begin_date) !!},
                        end_date: {!! Html::encodeJsValue($condition->end_date) !!},
                        activity_category_item_id: {!! Html::encodeJsValue($condition->activity_category_item_id, 'array') !!},
                        keyword: {!! Html::encodeJsValue($modal_keyword) !!},
                        min_amount: {!! Html::encodeJsValue($condition->min_amount) !!},
                        max_amount: {!! Html::encodeJsValue($condition->max_amount) !!},
                        credit_flag: {!! Html::encodeJsValue($condition->credit_flag) !!},
                    },
                    function(data) {
                        showModal(data);
                    }
                );
            });

            // 編集押下
            $(".open_edit").click(function() {
                var selected_id = $(".open_edit").index(this) + 1;
                var activity_id = $("tr:eq(" + selected_id + ")").attr("data-id");

                $.get("/cost/variable/" + activity_id + "/edit",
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
    <div class="card card-body">
        {!! Form::open(['url' => 'summary/daily', 'id' => 'search_form', 'method' => 'get']) !!}
            <div class="row g-2 align-items-center form-group-adjust">
                <div class="col-md-8">
                    @if ($condition->hasDateRange())
                        {{-- 日付範囲で絞っている間は月のセレクトを出さない。
                             範囲と月の両方が送られると getDateRange は範囲を優先する
                             ので、月を選べても結果は変わらず、選択と表示が食い違う。

                             無効にして残す形も試したが、form-select は幅 100% で、
                             横に期間を並べると場所を取り合って縮む。縮んだ分は
                             ドロップダウンの矢印が月の末尾に重なって出た。
                             操作できない上に読めないものを置く意味がない。

                             代わりに効いている期間を出す。何も出さないと、
                             何で絞られているのかが画面から読めない。

                             表記は月別集計と揃える (Html::dateRange)。 --}}
                        <span class="text-nowrap">{{Html::dateRange($date_range)}}</span>
                    @else
                        {{-- 選択は Condition が決めた値を出す。ここで Request から
                             組み直していたころは、指定が無いときだけセレクトが当月を
                             出し、一覧は全期間を並べていた。 --}}
                        {!! Form::select('date_month', $month_list, $condition->date_month, ['class' => 'form-select', 'id' => 'date_month']) !!}
                    @endif
                </div>
                <div class="col-md-4">
                    <a class="btn btn-info btn-sm" id="open_condition">詳細検索</a>
                </div>
            </div>
        {!! Form::close() !!}
    </div>
@stop

@section('content')
    @include('layouts/delete_modal', ['action' => 'cost/variable'])

    @if ($activities->total())
    {!! Form::open(['url' => 'summary/daily', 'method' => 'get', 'id' => 'list-form']) !!}
        <table class="table table-striped table-hover">
            <colgroup>
                <col style="width: 11%" />
                <col style="width: 11%" />
                <col style="width: 19%" />
                <col style="width: 19%" />
                <col style="width: 8%" />
                <col style="width: 4%" />
                <col style="width: 14%" />
                <col style="width: 14%" />
            </colgroup>
            <thead>
                <tr>
                    <th class="text-center">
                        {!! Html::sortLabel('activity_date', '発生日', true) !!}
                    </th>
                    <th class="text-center">
                        {!! Html::sortLabel('activity_category_item_id', '小項目') !!}
                    </th>
                    <th class="text-center">
                        {!! Html::sortLabel('location', '場所') !!}
                    </th>
                    <th class="text-center">
                        {!! Html::sortLabel('content', '用途') !!}
                    </th>
                    <th class="text-center">
                        {!! Html::sortLabel('amount', '金額') !!}
                    </th>
                    <th class="text-center">
                        <span class="bi bi-credit-card"></span>
                        {!! Html::sortLabel('credit_flag', '') !!}
                    </th>
                    <th class="text-center">
                        {!! Html::sortLabel('create_date', '登録日時') !!}
                    </th>
                    <th class="text-center">操作</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($activities as $activity)
                <tr data-id="{{$activity->id}}">
                    <td class="text-center">
                        {{Html::date($activity->activity_date)}}
                    </td>
                    <td>{{{$activity->activityCategoryItem->item_name}}}</td>
                    {{-- 場所は、今の絞り込みに location を足した日別集計へのリンクにする。
                         月別集計の利用頻度ランキングが同じ遷移をしており、そちらと揃える。

                         期間は Condition が持っている形のまま渡す。月を見ているなら
                         date_month、日付範囲で絞っているなら begin_date / end_date が
                         載る。ここで解決済みの実日付を足すと、月を見ているだけの人が
                         踏んだ先まで「日付範囲指定」の画面になり、月のセレクトが
                         操作不可になっていた。期間が必ず入っているのは、指定の無い
                         ときに Condition が当月を埋めるため。

                         小項目の絞り込みだけは外す。場所を押すのは「この店で何に
                         使ったか」を見たいときで、同じ店でも小項目は分かれる
                         (食費と外食費など)。引き継いでいたころは、小項目で絞った
                         一覧から場所を押すと、その小項目の記録しか出ず、別の小項目で
                         付けた同じ店の記録が無いように見えていた。

                         空欄はリンクにしない。押しても絞り込みが効かず (Service 側が
                         strlen で捨てる)、同じ一覧が出るだけのため。 --}}
                    <td>
                        @if (strlen($activity->location ?? ''))
                            @php
                                $location_queries = array_merge($condition->toArray(), [
                                    'location' => $activity->location,
                                    'activity_category_item_id' => [],
                                ]);
                            @endphp
                            {!! Html::linkWithQueryString('/summary/daily', $location_queries, $activity->location) !!}
                        @endif
                    </td>
                    <td>{{{$activity->content}}}</td>
                    <td class="text-end">{!! Html::amount($activity->amount) !!}</td>
                    <td class="text-center">
                        @if ($activity->credit_flag)
                            <span class="bi bi-check-lg"></span>
                        @endif
                    </td>
                    <td class="text-center">{{Html::datetime($activity->create_date)}}</td>
                    <td class="text-center">
                        {!! Form::button('編集', ['class' => 'btn btn-primary open_edit']) !!}
                        {!! Form::button('削除', ['class' => 'btn btn-secondary open_delete', 'data-bs-toggle' => 'modal', 'data-bs-target' => '#delete-modal']) !!}
                    </td>
                </tr>
                @endforeach
            </tbody>
        </table>
        {{-- 件数は絞り込みに当たった全件 (total)。このページに並んでいる行数
             (count) ではない。隣の合計金額が全ページ分なので、範囲を揃えないと
             「50 件で合計がこの額」と読まれ、1 件あたりの額が合わなく見える。

             合計金額とは行を分ける。1 行に並べると 2 つの数字が続けて読め、
             どこまでが件数なのかが見分けにくかった。 --}}
        <div class="text-end">
            件数: {{number_format($activities->total())}}件
        </div>
        <div class="text-end">
            合計金額: {!! Html::amount($activities->total_amount) !!}
        </div>
        {{-- 番号は出さず「前へ / 次へ」だけ。ページ数が多く、番号を並べても
             行が埋まるだけで選べないため。 --}}
        <div class="text-end">{!! $activities->render('pagination::simple-bootstrap-5') !!}</div>
        {!! Form::close() !!}
    @else
        <p>データがありません。</p>
    @endif
@stop
