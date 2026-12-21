@extends('flarum.forum::layouts.basic')

@section('content')
  <p>{{ $message }}</p>
  <a href="{{ $returnUrl }}">{{ $backLabel }}</a>
@endsection
