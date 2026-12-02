@extends('layouts.master')

@section('title')
登録完了
@stop

@section('content')
    <div class="text-center">
        <p class="lead">ご登録ありがとうございました! それではさっそく使い始めましょう!</p>
        {{-- 行き先が決まっているのでリンクにする。以前はボタンに JS で
             $(":button") を束ねており、ナビの開閉・検索・ログアウトのボタンまで
             ダッシュボードへ飛ばしていた。狭い画面ではメニューが開けなかった。 --}}
        <a href="/dashboard" class="btn btn-info btn-lg">ホームへ移動する</a>
    </div>
@stop
