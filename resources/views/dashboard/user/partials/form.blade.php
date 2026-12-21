<div class="row">
    <div class="col-md-12">
        <div class="form-group">
            {{ Form::label('email', 'Email') }}
            {{ Form::email('email', null, ['class' => 'form-control']) }}
        </div>
    </div>
</div>

@if (isset($showPasswordTip) && $showPasswordTip)
    <h6 class="heading-small text-muted">To change your password, enter it twice and save your changes.</h6>
@endif

<div class="row">
    <div class="col-md-6">
        <div class="form-group">
            {{ Form::label('password', 'Password') }}
            {{ Form::password('password', ['class' => 'form-control']) }}
        </div>
    </div>
    <div class="col-md-6">
        <div class="form-group">
            {{ Form::label('password_confirmation', 'Confirm password') }}
            {{ Form::password('password_confirmation', ['class' => 'form-control']) }}
        </div>
    </div>
</div>

<h6 class="heading-small text-muted">Basic information</h6>
<div class="row">
    <div class="col-md-8">
        <div class="form-group">
            {{ Form::label('name', 'Name') }}
            {{ Form::text('name', null, ['class' => 'form-control']) }}
        </div>
    </div>
    <div class="col-md-4">
    <div class="form-group">
            {{ Form::label('profile', 'Profile') }}
            {{ Form::select('profile', [
                '0' => 'Administrator',
                '1' => 'Institution',
                '2' => 'User',
            ], null, array('class' => 'form-control')) }}
        </div>
    </div>
</div>
