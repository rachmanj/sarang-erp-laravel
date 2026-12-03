@extends('layouts.main')

@section('title_page')
    Daftar Dokumen Aging — {{ $titleSuffix }}
@endsection

@section('breadcrumb_title')
    <li class="breadcrumb-item"><a href="{{ route('dashboard') }}">Dashboard</a></li>
    <li class="breadcrumb-item active">Daftar Dokumen Aging</li>
@endsection

@section('content')
    <section class="content">
        <div class="container-fluid">
            <div class="mb-3">
                <a href="{{ route('dashboard', array_filter(['entity_id' => $selectedEntityId])) }}" class="btn btn-sm btn-outline-secondary">
                    <i class="fas fa-arrow-left"></i> Kembali ke Dashboard
                </a>
            </div>

            <div class="card card-outline card-primary">
                <div class="card-header d-flex flex-wrap justify-content-between align-items-center">
                    <h3 class="card-title mb-2 mb-md-0">Daftar Dokumen Aging — {{ $titleSuffix }}</h3>
                    <p class="text-muted small mb-0 w-100 w-md-auto ml-md-3">
                        {{ number_format($docCount, 0, ',', '.') }} dokumen · sisa Rp {{ number_format($totalRemaining, 0, ',', '.') }}
                    </p>
                </div>
                <div class="card-body border-bottom">
                    <form method="GET" action="{{ route('reports.aging-documents') }}" class="form-row align-items-end">
                        <div class="form-group col-md-2">
                            <label class="small mb-1">Jenis</label>
                            <select name="type" class="form-control form-control-sm">
                                <option value="ar" @selected($type === 'ar')>Piutang (AR)</option>
                                <option value="ap" @selected($type === 'ap')>Utang (AP)</option>
                            </select>
                        </div>
                        <div class="form-group col-md-2">
                            <label class="small mb-1">Bucket</label>
                            <select name="bucket" class="form-control form-control-sm">
                                <option value="all" @selected($bucket === 'all')>{{ $bucketLabels['all'] }}</option>
                                @foreach ($buckets as $bucketKey)
                                    <option value="{{ $bucketKey }}" @selected($bucket === $bucketKey)>
                                        {{ $bucketLabels[$bucketKey] }}
                                    </option>
                                @endforeach
                            </select>
                        </div>
                        <div class="form-group col-md-2">
                            <label class="small mb-1">Entitas</label>
                            <select name="entity_id" class="form-control form-control-sm">
                                <option value="" @selected(empty($selectedEntityId))>Semua entitas</option>
                                @foreach ($companyEntities as $entity)
                                    <option value="{{ $entity->id }}" @selected((int) $selectedEntityId === (int) $entity->id)>
                                        {{ $entity->name }}
                                    </option>
                                @endforeach
                            </select>
                        </div>
                        <div class="form-group col-md-2">
                            <label class="small mb-1">Per tanggal</label>
                            <input type="date" name="as_of" value="{{ $asOf }}" class="form-control form-control-sm">
                        </div>
                        <div class="form-group col-md-3">
                            <label class="small mb-1">Cari</label>
                            <input type="text" name="q" value="{{ $search }}" class="form-control form-control-sm"
                                placeholder="No. dokumen atau nama partner">
                        </div>
                        <div class="form-group col-md-3 d-flex flex-wrap gap-2">
                            <button type="submit" class="btn btn-sm btn-primary mr-2 mb-1">Terapkan</button>
                            <a href="{{ route('reports.aging-documents', array_merge(request()->query(), ['export' => 'csv'])) }}"
                                class="btn btn-sm btn-outline-success mb-1">Export CSV</a>
                        </div>
                    </form>
                </div>
                <div class="card-body p-0 table-responsive">
                    <table class="table table-bordered table-striped table-sm mb-0">
                        <thead>
                            <tr>
                                <th>No. Dokumen</th>
                                <th>Tanggal</th>
                                <th>Jatuh Tempo</th>
                                <th class="text-right">Umur (hari)</th>
                                <th>Bucket</th>
                                <th>{{ $partnerColumn }}</th>
                                <th>Entitas</th>
                                <th class="text-right">Total</th>
                                <th class="text-right">Sudah Dibayar</th>
                                <th class="text-right">Sisa</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($documents as $doc)
                                <tr>
                                    <td>{{ $doc->invoice_no }}</td>
                                    <td>{{ $doc->date ? \Illuminate\Support\Carbon::parse($doc->date)->format('d/m/Y') : '—' }}</td>
                                    <td>{{ $doc->due_date ? \Illuminate\Support\Carbon::parse($doc->due_date)->format('d/m/Y') : '—' }}</td>
                                    <td class="text-right">{{ (int) $doc->age_days }}</td>
                                    <td>{{ $bucketLabels[$doc->aging_bucket] ?? $doc->aging_bucket }}</td>
                                    <td>{{ $doc->partner_name }}</td>
                                    <td>{{ $doc->entity_name ?? '—' }}</td>
                                    <td class="text-right">Rp {{ number_format((float) $doc->total_amount, 0, ',', '.') }}</td>
                                    <td class="text-right">Rp {{ number_format((float) $doc->paid_amount, 0, ',', '.') }}</td>
                                    <td class="text-right font-weight-bold">Rp {{ number_format((float) $doc->remaining, 0, ',', '.') }}</td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="10" class="text-center text-muted py-4">Tidak ada dokumen untuk filter ini.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                @if ($documents->hasPages())
                    <div class="card-footer">
                        {{ $documents->links() }}
                    </div>
                @endif
            </div>
        </div>
    </section>
@endsection