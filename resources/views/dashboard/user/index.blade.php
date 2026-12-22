@extends('adminlte::page')

@section('content')
    @error('pid_batch')
        <div class="alert alert-danger" role="alert">{{ $message }}</div>
    @enderror
    @if (session('message'))
        <div class="alert alert-{{ session('code') }} alert-dismissible">
            <button type="button" class="close" data-dismiss="alert" aria-hidden="true">×</button>
            {{ session('message') }}
        </div>
    @endif
    <a href="{{ route('users.create') }}" class="btn btn-custom btn-sm" style="margin-bottom: 10px;">NEW USER</a>
    <div class="box">
        <div class="box-header with-border">
            <h4 class="box-title">User List</h4>
            <div class="pull-right col-md-4" style="padding: 0px;">
                {{ Form::open(['method' => 'GET', 'route' => ['users.index'], 'style' => 'display: inline']) }}
                    <div class="input-group input-group-sm">
                        <input value="{{ $s }}" type="text" class="form-control input-sm" name="s" placeholder="Search by name">
                        <span class="input-group-btn">
                            <button type="submit" class="btn btn-custom btn-flat"><i class="fa fa-search"></i></button>
                        </span>
                    </div>
                {{ Form::close() }}
            </div>
        </div>
        <div class="box-body no-padding">
            <div class="table-responsive">
                <table class="table">
                    <thead class="thead-light">
                        <tr>
                            <th>Access Profile</th>
                            <th>Name</th>
                            <th>Registration Date</th>
                            <th>Last Login</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($users as $user)
                            <tr>
                                <td>{{ $user->getProfileDescriptionAttribute() }}</td>
                                <td>{{ $user->name }}</td>
                                <td>{{ $user->getRegistration() }}</td>
                                <td>{{ $user->last_login_at }}</td>
                                <td>
                                    <a href="{{ route('users.edit', $user->id) }}" alt="Edit" title="Edit" class="btn btn-primary btn-sm"><i class="fa fa-pencil-alt"></i></a>
                                    <button type="button" class="btn btn-danger btn-sm" aria-label="Delete user"
                                        data-toggle="modal" data-target="#confirm-delete"
                                        data-delete-url="{{ route('users.destroy', $user) }}"
                                        data-delete-label="user {{ $user->email }}">
                                        <i class="fa fa-trash" aria-hidden="true"></i>
                                    </button>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5">No users found.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
        <div class="box-footer clearfix">
              {{ ($users != null)? $users->links(): null }}
        </div>
    </div>
    @include('dashboard.partials.confirm-delete')
@stop
