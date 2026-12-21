{{-- DEC-024 — Administration des versions de contrat / CGU. --}}
<x-master-layout>
    <div class="container-fluid">

        <div class="alert alert-warning" role="alert">
            {{ __('message.contract_warning_published') }}
        </div>

        <div class="row">
            <div class="col-lg-12">
                <div class="card card-block card-stretch">
                    <div class="card-header">
                        <h4 class="card-title mb-0">{{ __('message.contract_new_version') }}</h4>
                    </div>
                    <div class="card-body">
                        <form method="POST" action="{{ route('contract-version.store') }}" enctype="multipart/form-data">
                            @csrf
                            @if ($errors->any())
                                <div class="alert alert-danger">
                                    <ul class="mb-0">
                                        @foreach ($errors->all() as $error)
                                            <li>{{ $error }}</li>
                                        @endforeach
                                    </ul>
                                </div>
                            @endif
                            <div class="row">
                                <div class="form-group col-md-3">
                                    <label class="form-control-label">{{ __('message.contract_audience') }} <span class="text-danger">*</span></label>
                                    <select name="audience" class="form-control" required>
                                        @foreach ($audiences as $audience)
                                            <option value="{{ $audience }}" @selected(old('audience') === $audience)>
                                                {{ __('message.contract_audience_' . $audience) }}
                                            </option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="form-group col-md-3">
                                    <label class="form-control-label">{{ __('message.version') }} <span class="text-danger">*</span></label>
                                    <input type="text" name="version" class="form-control" placeholder="1.1" value="{{ old('version') }}" required>
                                </div>
                                <div class="form-group col-md-6">
                                    <label class="form-control-label">{{ __('message.title') }}</label>
                                    <input type="text" name="title" class="form-control" value="{{ old('title') }}">
                                </div>
                                <div class="form-group col-md-6">
                                    <label class="form-control-label">{{ __('message.contract_pdf') }}</label>
                                    <input type="file" name="contract_document" class="form-control" accept="application/pdf">
                                    <small class="text-muted">{{ __('message.contract_need_text_or_pdf') }}</small>
                                </div>
                                <div class="form-group col-md-6">
                                    <label class="form-control-label">{{ __('message.contract_text') }}</label>
                                    <textarea name="content" class="form-control" rows="4">{{ old('content') }}</textarea>
                                </div>
                                <div class="form-group col-md-12">
                                    <div class="custom-control custom-checkbox">
                                        <input type="checkbox" name="activate" value="1" class="custom-control-input" id="activate">
                                        <label class="custom-control-label" for="activate">{{ __('message.contract_activate_now') }}</label>
                                    </div>
                                </div>
                            </div>
                            <button type="submit" class="btn btn-primary">{{ __('message.save') }}</button>
                        </form>
                    </div>
                </div>
            </div>
        </div>

        @foreach ($audiences as $audience)
            <div class="row">
                <div class="col-lg-12">
                    <div class="card card-block card-stretch">
                        <div class="card-header">
                            <h4 class="card-title mb-0">{{ __('message.contract_audience_' . $audience) }}</h4>
                        </div>
                        <div class="card-body">
                            @php $list = $versions[$audience] ?? collect(); @endphp
                            @if ($list->isEmpty())
                                <p class="mb-0 text-muted">{{ __('message.contract_no_version') }}</p>
                            @else
                                <div class="table-responsive">
                                    <table class="table table-striped w-100">
                                        <thead>
                                            <tr>
                                                <th>{{ __('message.version') }}</th>
                                                <th>{{ __('message.title') }}</th>
                                                <th>{{ __('message.status') }}</th>
                                                <th>{{ __('message.contract_published_at') }}</th>
                                                <th>{{ __('message.contract_fingerprint') }}</th>
                                                <th>{{ __('message.contract_acceptances_count') }}</th>
                                                <th>{{ __('message.action') }}</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach ($list as $version)
                                                <tr>
                                                    <td>{{ $version->version }}</td>
                                                    <td>
                                                        {{ $version->title }}
                                                        @if ($version->document_url)
                                                            <a href="{{ $version->document_url }}" target="_blank" rel="noopener" class="ml-2">
                                                                {{ __('message.contract_pdf') }}
                                                            </a>
                                                        @endif
                                                    </td>
                                                    <td>
                                                        @if ($version->is_active)
                                                            <span class="badge badge-success">{{ __('message.contract_active') }}</span>
                                                        @else
                                                            <span class="badge badge-secondary">{{ __('message.contract_archived') }}</span>
                                                        @endif
                                                    </td>
                                                    <td>{{ $version->published_at ? $version->published_at->format('d/m/Y H:i') : '-' }}</td>
                                                    <td><code>{{ substr($version->content_hash ?? '', 0, 12) }}</code></td>
                                                    <td>{{ $version->acceptances_count }}</td>
                                                    <td>
                                                        @if ($version->is_active)
                                                            <a href="{{ route('contract-version.archive', $version->id) }}" class="btn btn-sm btn-outline-secondary">
                                                                {{ __('message.contract_archive') }}
                                                            </a>
                                                        @else
                                                            <a href="{{ route('contract-version.activate', $version->id) }}" class="btn btn-sm btn-primary">
                                                                {{ __('message.contract_activate') }}
                                                            </a>
                                                        @endif
                                                    </td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            @endif
                        </div>
                    </div>
                </div>
            </div>
        @endforeach

    </div>
</x-master-layout>
