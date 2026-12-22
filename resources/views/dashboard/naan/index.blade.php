@extends('adminlte::page')

@section('title', 'NAANs')

@section('css')
    @include('dashboard.partials.registry-design')
@stop

@section('content')
<div class="authority-page">
    <nav class="authority-breadcrumb" aria-label="Breadcrumb"><a href="{{ route('home.index') }}">Home</a> <span class="mx-2">/</span> NAANs</nav>
    <header class="authority-page-heading"><h1>NAAN registry</h1><p>Manage registered namespaces and their organization details.</p></header>
    <div class="row">
        <div class="col-12">
            @error('naan')
                <div class="alert alert-warning" role="alert">{{ $message }}</div>
            @enderror
            @if (session('success'))
                <div class="alert alert-success alert-dismissible">
                    <button type="button" class="close" data-dismiss="alert" aria-hidden="true">×</button>
                    <h5><i class="icon fas fa-check"></i> Success!</h5>
                    {{ session('success') }}
                </div>
            @endif

            <div class="authority-panel">
                <div class="authority-panel-heading">
                    <span class="authority-section-icon" aria-hidden="true"><i class="fas fa-hashtag"></i></span>
                    <div><h2>Registered NAANs</h2><p>Namespaces available for assignment to authorities.</p></div>
                </div>
                @can('operate-dashboard')
                    <div class="authority-panel-body">
                        <a href="{{ route('naans.create') }}" class="btn btn-primary"><i class="fas fa-plus mr-1"></i> New NAAN</a>
                    </div>
                @endcan
                <!-- /.card-header -->
                <div class="table-responsive">
                    <table class="table table-hover text-nowrap">
                        <thead>
                            <tr>
                                <th>NAAN</th>
                                <th>Organization</th>
                                <th>Acronym</th>
                                <th>Contact</th>
                                <th>Status</th>
                                @can('operate-dashboard')
                                    <th>Actions</th>
                                @endcan
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($naans as $naan)
                                <tr>
                                    <td><strong>{{ $naan->naan }}</strong></td>
                                    <td>{{ $naan->organization_name }}</td>
                                    <td>{{ $naan->organization_acronym ?: '—' }}</td>
                                    <td>{{ $naan->contact_name ?: '—' }}</td>
                                    <td>
                                        @if($naan->status == 'active')
                                            <span class="badge badge-success">Active</span>
                                        @else
                                            <span class="badge badge-secondary">{{ ucfirst($naan->status) }}</span>
                                        @endif
                                    </td>
                                    @can('operate-dashboard')
                                        <td>
                                            <a href="{{ route('naans.edit', $naan->id) }}" class="btn btn-sm btn-outline-primary">
                                                <i class="fas fa-edit"></i> Edit
                                            </a>
                                            @can('administer-dashboard')
                                                @if($naan->authorities_exists)
                                                    <span class="text-muted ml-2">Linked to an authority</span>
                                                @else
                                                    <button type="button" class="btn btn-sm btn-outline-danger"
                                                        data-toggle="modal" data-target="#confirm-delete"
                                                        data-delete-url="{{ route('naans.destroy', $naan) }}"
                                                        data-delete-label="NAAN {{ $naan->naan }}">
                                                        <i class="fas fa-trash"></i> Delete
                                                    </button>
                                                @endif
                                            @endcan
                                        </td>
                                    @endcan
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="6" class="text-center">No NAANs found.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <!-- /.card-body -->
            </div>
            <!-- /.card -->
        </div>
    </div>
</div>
@can('administer-dashboard')
    @include('dashboard.partials.confirm-delete')
@endcan
@stop
