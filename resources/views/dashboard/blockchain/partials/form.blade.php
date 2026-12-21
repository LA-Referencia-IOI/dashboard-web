

<h6 class="heading-small text-muted">Basic information</h6>
<div class="row">
    <div class="col-md-2">
        <div class="form-group">
            {{ Form::label('institution_id', 'Institution ID') }}
            {{ Form::text('institution_id', null, ['class' => 'form-control']) }}
        </div>
    </div>
    <div class="col-md-2">
        <div class="form-group">
            {{ Form::label('number_nodes', 'Number of nodes') }}
            {{ Form::text('number_nodes', null, ['class' => 'form-control']) }}
        </div>
    </div>
    <div class="col-md-6">
    <div class="form-group">
            {{ Form::label('type', 'Node type') }}
            {{ Form::select('type', [
                'Main dARK' => 'Main dARK',
                'External Fullnode ' => 'External full node',
                'External Observator Node ' => 'External observer node'
            ], null, array('class' => 'form-control')) }}
        </div>
    </div>
    </div>
</div>
<div class="row">
    <div class="col-md-8">
        <div class="form-group">
                {{ Form::label('local', 'Local') }}
                {{ Form::select('local', [
                    'Aws' => 'AWS',
                    'Azure' => 'Azure',
                    'Private server' => 'Private server'
                ], null, array('class' => 'form-control')) }}
            </div>
        </div>
        <div class="form-group">
                {{ Form::label('status', 'Payload Schema') }}
                {{ Form::select('status', [
                    'enable' => 'enable',
                    'disable' => 'disable'
                ], null, array('class' => 'form-control')) }}
            </div>
        </div>
    </div>
    <div class="form-group">
            {{ Form::label('url', 'Url') }}
            {{ Form::text('url', null, ['class' => 'form-control']) }}
        </div>
        <div class="form-group">
            {{ Form::label('enodes', 'Enodes (To use , to separate)') }}
            {{ Form::text('enodes', null, ['class' => 'form-control']) }}
        </div>
</div>


