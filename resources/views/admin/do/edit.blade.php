@extends('layouts.admin')

@section('title', 'Edit DO - Kanesan UBS Backend')

@section('page-title', 'Edit DO')

@section('breadcrumbs')
    <li class="breadcrumb-item"><a href="/dashboard">Home</a></li>
    <li class="breadcrumb-item"><a href="{{ route('admin.do.index') }}">DO Mgmt.</a></li>
    <li class="breadcrumb-item"><a href="{{ route('admin.do.show', $order->id) }}">{{ $order->reference_no }}</a></li>
    <li class="breadcrumb-item active">Edit</li>
@endsection

@section('card-title', 'Edit Delivery Order (DO) - ' . $order->reference_no)

@section('admin-content')
    <form action="{{ route('admin.do.update', $order->id) }}" method="POST">
        @csrf
        @method('PUT')

        @include('admin.do._form', ['order' => $order])

        <div class="mt-4 d-flex justify-content-between">
            <a href="{{ route('admin.do.index') }}" class="btn btn-secondary">
                <i class="fas fa-arrow-left"></i> Cancel
            </a>
            <button type="submit" class="btn btn-primary">
                <i class="fas fa-save"></i> Update DO
            </button>
        </div>
    </form>
@endsection
