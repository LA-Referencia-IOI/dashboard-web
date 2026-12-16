@extends('adminlte::page')

@section('content')
    @if (session('message'))
        <div class="alert alert-{{ session('code') }} alert-dismissible">
            <button type="button" class="close" data-dismiss="alert" aria-hidden="true">×</button>
            {{ session('message') }}
        </div>
    @endif
    <!-- <a href="{{ route('institutions.create-ark') }}" class="btn btn-custom btn-sm" style="margin-bottom: 10px;">NEW ARK REGISTRATION</a> -->
    <!-- <a href="{{ route('institutions.export-ark-txt') }}" class="btn btn-custom btn-sm" style="margin-bottom: 10px;">EXPORT TXT</a> -->
    <a href="{{ route('institutions.ark-json-all') }}" class="btn btn-custom btn-sm" style="margin-bottom: 10px;">EXPORT JSON</a>

    <div class="box">
        <div class="box-header with-border">
            <h4 class="box-title">Recent ARKs Stored in Blockchain</h4>
        </div>
        <div class="box-body no-padding">
            <div class="table-responsive">
                <table class="table table-hover">
                    <thead class="thead-light">
                        <tr>
                            <th>PID</th>
                            <th>Name</th>
                            <th>NAAN</th>
                            <th>Owner</th>
                            <th>URL</th>
                            <th>CID</th>
                            <th>RESOLVER-Metadata</th>
                        </tr>
                    </thead>
                    <tbody id="arks-table-body">
                        <tr>
                            <td colspan="7" class="text-center py-4">
                                <i class="fas fa-spinner fa-spin fa-2x text-muted"></i>
                                <p class="mt-2 text-muted">Loading recent ARKs from the blockchain...</p>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- Metadata Modal -->
    <div class="modal fade" id="metadataModal" tabindex="-1" role="dialog" aria-labelledby="metadataModalLabel" aria-hidden="true">
      <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
          <div class="modal-header">
            <h5 class="modal-title" id="metadataModalLabel">ARK Metadata</h5>
            <button type="button" class="close" data-dismiss="modal" aria-label="Close">
              <span aria-hidden="true">&times;</span>
            </button>
          </div>
          <div class="modal-body" style="max-height: 60vh; overflow-y: auto;">
            <pre id="metadataContent" style="background: #f4f6f9; padding: 10px; border-radius: 4px;"><i class="fas fa-spinner fa-spin"></i> Loading metadata...</pre>
          </div>
          <div class="modal-footer">
            <button type="button" class="btn btn-secondary" data-dismiss="modal">Close</button>
          </div>
        </div>
      </div>
    </div>
@stop

@section('js')
<script>
    document.addEventListener("DOMContentLoaded", function() {
        const tableBody = document.getElementById('arks-table-body');
        const recentArksUrl = @json(route('arks.api.recent'));
        const metadataApiUrl = @json(route('arks.api.metadata'));

        const esc = (v) => String(v ?? '').replace(/[&<>"']/g, c => ({
            '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
        }[c]));
        const safeHref = (u) => {
            try {
                const parsed = new URL(u, window.location.origin);
                return (parsed.protocol === 'http:' || parsed.protocol === 'https:') ? parsed.href : '#';
            } catch (e) {
                return '#';
            }
        };

        fetch(`${recentArksUrl}?limit=5`)
            .then(response => response.json())
            .then(data => {
                tableBody.innerHTML = ''; // Clear loading state
                
                if (data.error) {
                    tableBody.innerHTML = '<tr><td colspan="7" class="text-center text-danger py-4"><i class="fas fa-exclamation-triangle"></i> ' + data.message + '</td></tr>';
                    return;
                }

                if (!data.arks || data.arks.length === 0) {
                    tableBody.innerHTML = '<tr><td colspan="7" class="text-center text-muted py-4">No ARKs found on the blockchain.</td></tr>';
                    return;
                }

                data.arks.forEach(ark => {
                    const tr = document.createElement('tr');

                    const owner = ark.owner || '';
                    const ownerShort = owner ? owner.substring(0, 8) + '...' + owner.substring(owner.length - 6) : 'N/A';
                    const cid = ark.cid || '';
                    const cidShort = cid ? cid.substring(0, 10) + '...' : 'N/A';

                    const metadataUrl = `${metadataApiUrl}?pid=${encodeURIComponent(ark.pid || '')}`;

                    tr.innerHTML = `
                        <td><strong>${esc(ark.pid) || 'N/A'}</strong></td>
                        <td>${esc(ark.name) || 'N/A'}</td>
                        <td><span class="badge badge-dark">${esc(ark.naan) || 'N/A'}</span></td>
                        <td><code title="${esc(owner)}">${esc(ownerShort)}</code></td>
                        <td><a href="${esc(safeHref(ark.url))}" target="_blank" rel="noopener noreferrer" class="btn btn-xs btn-outline-info"><i class="fas fa-external-link-alt"></i> Link</a></td>
                        <td><span class="text-muted" title="${esc(cid)}">${esc(cidShort)}</span></td>
                        <td><button type="button" class="btn btn-xs btn-warning btn-metadata"><i class="fas fa-code"></i> Original</button></td>
                    `;

                    tr.querySelector('.btn-metadata').addEventListener('click', () => showMetadata(metadataUrl, ark.pid || ''));
                    tableBody.appendChild(tr);
                });
            })
            .catch(error => {
                console.error("Error fetching recent ARKs:", error);
                tableBody.innerHTML = '<tr><td colspan="7" class="text-center text-danger py-4"><i class="fas fa-exclamation-triangle"></i> Failed to connect to the blockchain API.</td></tr>';
            });
    });

    window.showMetadata = function(url, pid) {
        document.getElementById('metadataModalLabel').innerText = `Original metadata for ${pid}`;
        document.getElementById('metadataContent').innerHTML = '<i class="fas fa-spinner fa-spin"></i> Loading metadata...';
        $('#metadataModal').modal('show');
        
        fetch(url)
            .then(response => response.text())
            .then(data => {
                // Since the API returns XML/text, we use textContent to display it safely
                document.getElementById('metadataContent').textContent = data;
            })
            .catch(error => {
                console.error("Error fetching metadata:", error);
                document.getElementById('metadataContent').innerText = 'Failed to load metadata. Please check if the Resolver API is reachable.';
            });
    };
</script>
@stop
