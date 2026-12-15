@extends('layouts.admin')

@section('title', 'Add DO - Kanesan UBS Backend')

@section('page-title', 'Add DO')

@section('breadcrumbs')
    <li class="breadcrumb-item"><a href="/dashboard">Home</a></li>
    <li class="breadcrumb-item"><a href="{{ route('admin.do.index') }}">DO Mgmt.</a></li>
    <li class="breadcrumb-item active">Add DO</li>
@endsection

@section('card-title', 'Create New Delivery Order (DO)')

@section('admin-content')
    <form action="{{ route('admin.do.store') }}" method="POST">
        @csrf

        @include('admin.do._form')

        <div class="mt-4 d-flex justify-content-between">
            <a href="{{ route('admin.do.index') }}" class="btn btn-secondary">
                <i class="fas fa-arrow-left"></i> Cancel
            </a>
            <button type="submit" class="btn btn-primary">
                <i class="fas fa-save"></i> Create DO
            </button>
        </div>
    </form>
@endsection
