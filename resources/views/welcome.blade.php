@extends('layouts.app')

@section('content')
    @include('partials.taglist')
    @include('partials.search')
    @include('glass.classic-widgets')

    @if((isset($apps) && $apps->first()) || (isset($categories) && $categories->first()))
        @include('sortable')        
    @else
    <div class="message-container2">
            <div class="alert alert-danger">
                    <p>{!! __('app.dash.no_apps', 
                        [
                            'link1' => \App\User::currentIsAdmin() ? '<a href="'.route('items.create', []).'">'.__('app.dash.link1').'</a>' : __('app.dash.link1'),
                            'link2' => '<a id="pin-item" href="">'.__('app.dash.link2').'</a>'
                        ]) !!}</p>
                    </div>
                    
    </div>
        <div id="sortable">
        @include('add')
        </div>
    @endif


@endsection