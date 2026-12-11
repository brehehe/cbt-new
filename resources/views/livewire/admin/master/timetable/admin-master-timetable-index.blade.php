<div>
    @include('livewire.admin.master.timetable.admin-master-timetable-modal')
    @if(is_lemes())
        @include('livewire.admin.master.timetable.admin-master-timetable-modal-camera-attendance')
        @include('livewire.admin.master.timetable.admin-master-timetable-modal-recap-attendance')
        @include('livewire.admin.master.timetable.admin-master-timetable-modal-detail-qrcode')
    @endif
    <div class="mb-4">
        <div class="flex items-center justify-between">
            <div>
                <h1 class="text-2xl font-bold text-[color:var(--primary)]">
                    Jadwal</h1>
                {{-- <p class="text-gray-600">Kelola produk yang tersedia di toko Anda dengan mudah.</p> --}}
            </div>
            <div class="flex items-center gap-2">
                @if(is_lemes())
                    <button wire:click="openAttendanceScanner"
                        class="flex items-center gap-1.5 px-3.5 py-2 text-sm font-bold text-slate-950 bg-amber-400 hover:bg-amber-500 rounded-lg shadow-sm transition cursor-pointer">
                        <i class="fas fa-camera"></i>
                        <span>Absen (Buka Kamera)</span>
                    </button>
                @endif
                @if(!auth()->user()->hasRole(['Pengawas', 'pengawas']))
                    <button wire:click="syncAllQuestions()" wire:loading.attr="disabled" wire:target="syncAllQuestions"
                        class="flex items-center px-3 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 shadow-sm transition">
                        <svg class="w-4 h-4 mr-1.5 animate-spin-hover" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15" />
                        </svg>
                        Sinkronkan Semua Soal
                    </button>
                @endif
                <button wire:click="$refresh"
                    class="flex items-center px-3 py-2 text-sm font-medium text-gray-700 bg-white border border-gray-300 rounded-lg hover:bg-gray-50 shadow-sm transition">
                    <svg class="w-4 h-4 mr-1.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15" />
                    </svg>
                    Refresh
                </button>
                @if(!auth()->user()->hasRole(['Pengawas', 'pengawas']))
                    <button wire:click="openCreateModal"
                        class="{{ in_array(config('app.name_slug'), ['pro-cbt']) ? 'btn btn-warning' : 'btn btn-primary' }}">
                        <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24"
                            stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
                        </svg>
                        Tambah Jadwal
                    </button>
                @endif
            </div>
        </div>
    </div>

    <!-- Table Controls -->
    <div class="flex flex-col md:flex-row justify-between items-center mb-6 gap-4">
        <div class="flex flex-wrap items-center gap-3">
            <div class="flex items-center bg-white rounded-lg shadow-sm border border-gray-200 px-3 py-2">
                <span class="text-sm text-gray-600 mr-2">Tampil</span>
                <select
                    class="form-select text-sm border-none focus:ring-0 p-0 text-gray-700 font-semibold bg-transparent w-12"
                    wire:model.live='perPage'>
                    <option value="5">5</option>
                    <option value="10">10</option>
                    <option value="25">25</option>
                    <option value="50">50</option>
                    <option value="100">100</option>
                </select>
                <span class="text-sm text-gray-600 ml-2">data</span>
            </div>

            <div class="flex items-center bg-white rounded-lg shadow-sm border border-gray-200 px-3 py-2">
                <span class="text-sm text-gray-600 mr-2">Filter</span>
                <select
                    class="form-select text-sm border-none focus:ring-0 p-0 text-gray-700 font-semibold bg-transparent"
                    wire:model.live='filter_simulation'>
                    <option value="all">Semua Jadwal</option>
                    <option value="false">Ujian Resmi</option>
                    <option value="true">Simulasi / Latihan</option>
                </select>
            </div>
        </div>

        <div class="w-full md:w-72">
            <div class="relative">
                <div class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none">
                    <i class="fas fa-search text-gray-400"></i>
                </div>
                <input type="text"
                    class="block w-full pl-10 pr-3 py-2 border border-gray-300 rounded-lg leading-5 bg-white placeholder-gray-500 focus:outline-none focus:placeholder-gray-400 focus:ring-1 focus:ring-primary focus:border-primary sm:text-sm transition duration-150 ease-in-out"
                    placeholder="Cari Sesuatu..." wire:model.live='search'>
            </div>
        </div>
    </div>

    <!-- Table Section -->
    @if(is_lemes())
        <div class="mb-6">
            @include('livewire.admin.master.timetable.admin-master-timetable-index-lemes')
        </div>

        <!-- Pagination for LEMES -->
        <div class="p-4 bg-white rounded-2xl border border-slate-200 shadow-sm flex flex-col sm:flex-row items-center justify-between gap-3 text-xs text-slate-600 mb-6">
            <div>
                Menampilkan <span class="font-bold text-slate-900">{{ $timetables->firstItem() ?? 0 }}</span> sampai
                <span class="font-bold text-slate-900">{{ $timetables->lastItem() ?? 0 }}</span> dari
                <span class="font-bold text-slate-900">{{ $timetables->total() }}</span> hasil
            </div>
            <div>
                {{ $timetables->links('vendor.livewire.custom') }}
            </div>
        </div>
    @else
    <div class="bg-white/80 backdrop-blur-sm rounded-xl shadow-lg border border-gray-100 overflow-hidden mb-6">
        <!-- Table Wrapper -->
        <div class="table-container overflow-x-auto">
            <table class="min-w-full table-auto border-collapse text-sm whitespace-nowrap">
                <thead class="bg-gray-100 text-gray-700">
                    <tr>
                        <th class="w-1 text-center px-3 py-2">No</th>
                        {{--<th class="px-3 py-2 text-left">Peserta</th>--}}
                        <th class="px-3 py-2 text-left">Nama</th>
                        <th class="px-3 py-2 text-left">Modul</th>
                        <th class="px-3 py-2 text-left">Ruang</th>
                        <th class="px-3 py-2 text-left">Sesi</th>
                        <th class="px-3 py-2 text-left">Waktu Mulai</th>
                        <th class="px-3 py-2 text-left">Waktu Selesai</th>
                        <th class="px-3 py-2 text-left">Token</th>
                        <th class="px-3 py-2 text-center">Kamera</th>
                        <th class="px-3 py-2 text-center">Recording</th>
                        <th class="px-3 py-2 text-center">Streaming</th>
                        <th class="w-1 text-center px-3 py-2">Aksi</th>
                    </tr>
                </thead>

                <tbody class="divide-y divide-gray-200">
                    @forelse ($timetables as $index => $timetable)
                        <tr class="hover:bg-gray-50">
                            <td class="text-center px-3 py-2">
                                {{ $timetables->firstItem() + $index }}
                            </td>
                            {{--<td class="px-3 py-2">{{ $timetable?->classmate->name ?? '-' }}</td>--}}
                            <td class="px-3 py-2">
                                <div class="font-medium text-gray-900">{{ $timetable?->name ?? '-' }}</div>
                                <div class="flex flex-wrap gap-1 mt-1">
                                    @if ($timetable->isSimulation())
                                        <span class="inline-flex items-center rounded bg-purple-100 px-1.5 py-0.5 text-xs font-semibold text-purple-700">
                                            Simulasi
                                        </span>
                                    @endif
                                    @if ($timetable->allowsRepeat())
                                        <span class="inline-flex items-center rounded bg-blue-100 px-1.5 py-0.5 text-xs font-semibold text-blue-700">
                                            Dapat Diulang
                                        </span>
                                    @endif
                                    @if (!$timetable->requiresToken())
                                        <span class="inline-flex items-center rounded bg-emerald-100 px-1.5 py-0.5 text-xs font-semibold text-emerald-700">
                                            Tanpa Token
                                        </span>
                                    @endif
                                </div>
                            </td>
                            <td class="px-3 py-2">{{ $timetable?->module?->name ?? '-' }}</td>
                            <td class="px-3 py-2">{{ $timetable?->examRoom?->name ?? '-' }}</td>
                            <td class="px-3 py-2">{{ $timetable?->examSession?->name ?? '-' }}</td>
                            <td class="px-3 py-2">{{ $timetable?->start_time }}</td>
                            <td class="px-3 py-2">{{ $timetable?->end_time }}</td>
                            <!-- Token -->
                            <td class="px-3 py-2">
                                @if (!$timetable->requiresToken())
                                    <span class="inline-flex items-center rounded-full bg-emerald-100 text-emerald-700 text-xs font-semibold px-2.5 py-0.5">
                                        Tanpa Token
                                    </span>
                                @elseif ($timetable->code)
                                    <div class="flex items-center gap-2">
                                        <span
                                            class="font-mono text-sm bg-gray-100 px-2 py-1 rounded">{{ $timetable->code }}</span>
                                        <button onclick="copyToClipboard('{{ trim($timetable->code) }}')"
                                            class="btn btn-icon text-gray-600 hover:text-blue-600 transition-colors"
                                            title="Copy Token">
                                            <i class="fa-solid fa-copy text-xs"></i>
                                        </button>
                                    </div>
                                @else
                                    <span class="text-gray-400">-</span>
                                @endif
                            </td>
                            <td class="px-3 py-2">
                                @if($timetable?->is_camera)
                                    <span
                                        class="inline-flex items-center rounded-full bg-green-100 text-green-700 text-xs font-semibold px-2.5 py-1">
                                        Iya
                                    </span>
                                @else
                                    <span
                                        class="inline-flex items-center rounded-full bg-gray-100 text-gray-600 text-xs font-semibold px-2.5 py-1">
                                        Tidak
                                    </span>
                                @endif
                            </td>
                            <td class="px-3 py-2">
                                @if($timetable?->is_recording)
                                    <span
                                        class="inline-flex items-center rounded-full bg-green-100 text-green-700 text-xs font-semibold px-2.5 py-1">
                                        Iya
                                    </span>
                                @else
                                    <span
                                        class="inline-flex items-center rounded-full bg-gray-100 text-gray-600 text-xs font-semibold px-2.5 py-1">
                                        Tidak
                                    </span>
                                @endif
                            </td>
                            <td class="px-3 py-2">
                                @if($timetable?->is_streaming)
                                    <span
                                        class="inline-flex items-center rounded-full bg-blue-100 text-blue-700 text-xs font-semibold px-2.5 py-1">
                                        Iya
                                    </span>
                                @else
                                    <span
                                        class="inline-flex items-center rounded-full bg-gray-100 text-gray-600 text-xs font-semibold px-2.5 py-1">
                                        Tidak
                                    </span>
                                @endif
                            </td>
                            <!-- Aksi -->
                            <td class="text-center px-3 py-2 relative">
                                <div class="flex items-center justify-center gap-1.5">
                                    @if(!auth()->user()->hasRole(['Pengawas', 'pengawas']))
                                        <button wire:click="startExamShortcut('{{ $timetable->id }}')"
                                            class="px-2.5 py-1.5 bg-emerald-600 hover:bg-emerald-700 text-white rounded-md text-xs font-semibold shadow-sm transition inline-flex items-center gap-1"
                                            title="Masuk / Ujicoba Halaman Ujian">
                                            <i class="fa-solid fa-play text-[10px]"></i>
                                            <span>Ujian</span>
                                        </button>
                                    @endif
                                    <div x-data="{ open: false, x: 0, y: 0 }"
                                         x-init="
                                             $watch('open', value => {
                                                 if (value) {
                                                     $nextTick(() => {
                                                         const btn = $refs.btn;
                                                         const dropdown = $refs.dropdown;
                                                         if (btn && dropdown) {
                                                             const rect = btn.getBoundingClientRect();
                                                             const dropdownHeight = dropdown.offsetHeight;
                                                             const dropdownWidth = dropdown.offsetWidth;
                                                             
                                                             x = rect.right + window.scrollX - dropdownWidth;
                                                             
                                                             const spaceAbove = rect.top;
                                                             const spaceBelow = window.innerHeight - rect.bottom;
                                                             
                                                             if (spaceBelow < dropdownHeight + 10 && spaceAbove > spaceBelow) {
                                                                 y = rect.top + window.scrollY - dropdownHeight - 4;
                                                             } else {
                                                                 y = rect.bottom + window.scrollY + 4;
                                                             }
                                                         }
                                                     });
                                                 }
                                             })
                                         "
                                         class="inline-block text-left">
                                        <button x-ref="btn"
                                            @click="open = !open"
                                            class="px-3 py-2 bg-gray-100 rounded-md hover:bg-gray-200 transition text-gray-700">
                                            <i class="fa-solid fa-ellipsis-vertical"></i>
                                        </button>

                                        <!-- Dropdown keluar body -->
                                        <template x-teleport="body">
                                            <div x-show="open" x-ref="dropdown" x-transition.opacity @click.away="open = false"
                                                class="absolute z-50 w-52 bg-white border border-gray-200 rounded-lg shadow-xl max-h-60 overflow-y-auto"
                                                :style="`top:${y}px; left:${x}px`">

                                                <ul class="py-1 text-sm text-gray-700">
                                                    @if(!auth()->user()->hasRole(['Pengawas', 'pengawas']))
                                                        <li>
                                                            <button wire:click="startExamShortcut('{{ $timetable->id }}')"
                                                                class="w-full text-left px-4 py-2 hover:bg-emerald-50 text-emerald-700 font-semibold border-b border-gray-100">
                                                                <i class="fa-solid fa-play mr-2 text-emerald-600"></i>
                                                                Masuk / Ujicoba Ujian
                                                            </button>
                                                        </li>
                                                    @endif
                                                    @if ($timetable->requiresToken() && !$timetable->code)
                                                        @if ($this->canGenerateToken())
                                                            <li>
                                                                <button wire:click="confirmGenerateToken('{{ $timetable->id }}')"
                                                                    class="w-full text-left px-4 py-2 hover:bg-gray-100">
                                                                    <i class="fa-solid fa-square-binary mr-2 text-green-600"></i>
                                                                    Generate Token
                                                                </button>
                                                            </li>
                                                        @endif
                                                        <li>
                                                            <a href="{{ route('admin.print.daftar-hadir', $timetable->id) }}"
                                                                target="_blank" class="block px-4 py-2 hover:bg-gray-100">
                                                                <i class="fa-solid fa-file-lines mr-2 text-blue-600"></i>
                                                                Cetak Daftar Hadir
                                                            </a>
                                                        </li>
                                                        <li>
                                                            <a href="{{ route('admin.print.berita-acara', $timetable->id) }}"
                                                                target="_blank" class="block px-4 py-2 hover:bg-gray-100">
                                                                <i class="fa-solid fa-file-signature mr-2 text-green-600"></i>
                                                                Cetak Berita Acara
                                                            </a>
                                                        </li>
                                                        <li>
                                                            <button wire:click="printCard('{{ $timetable->id }}')"
                                                                class="w-full text-left px-4 py-2 hover:bg-gray-100">
                                                                <i class="fa-solid fa-id-card mr-2 text-purple-600"></i>
                                                                Cetak Kartu Peserta
                                                            </button>
                                                        </li>
                                                        <li>
                                                            <button wire:click="syncQuestions('{{ $timetable->id }}')"
                                                                class="w-full text-left px-4 py-2 hover:bg-gray-100">
                                                                <i class="fa-solid fa-rotate mr-2 text-indigo-600"></i>
                                                                Sinkronkan Soal
                                                            </button>
                                                        </li>
                                                        <li>
                                                            <button wire:click="openModalSupervisor('{{ $timetable->id }}')"
                                                                class="w-full text-left px-4 py-2 hover:bg-gray-100">
                                                                <i class="fa-solid fa-user-shield mr-2 text-indigo-600"></i>
                                                                Ubah Pengawas
                                                            </button>
                                                        </li>
                                                        <li>
                                                            <button wire:click="edit('{{ $timetable->id }}')"
                                                                class="w-full text-left px-4 py-2 hover:bg-gray-100">
                                                                <i class="fa-solid fa-pen-to-square mr-2 text-blue-600"></i>
                                                                Edit
                                                            </button>
                                                        </li>
                                                        <li>
                                                            <button wire:click="confirmDelete('{{ $timetable->id }}')"
                                                                class="w-full text-left px-4 py-2 hover:bg-gray-100 text-red-600">
                                                                <i class="fa-solid fa-trash mr-2"></i> Hapus
                                                            </button>
                                                        </li>
                                                    @else
                                                        @if($timetable->is_streaming)
                                                            <li>
                                                                <button wire:click="liveSession('{{ $timetable->id }}')"
                                                                    class="w-full text-left px-4 py-2 hover:bg-gray-100">
                                                                    <i class="fa-solid fa-camera mr-2 text-blue-600"></i>
                                                                    Live Session
                                                                </button>
                                                            </li>
                                                        @endif
                                                        <li>
                                                            <button wire:click="sessionIndex('{{ $timetable->id }}')"
                                                                class="w-full text-left px-4 py-2 hover:bg-gray-100">
                                                                <i class="fa-solid fa-users mr-2 text-indigo-600"></i>
                                                                Kelola Sesi
                                                            </button>
                                                        </li>
                                                        @if($timetable->is_recording)
                                                            <li>
                                                                <button wire:click="confirmVideo('{{ $timetable->id }}')"
                                                                    class="w-full text-left px-4 py-2 hover:bg-gray-100">
                                                                    <i class="fa-solid fa-video mr-2 text-green-600"></i>
                                                                    Video
                                                                </button>
                                                            </li>
                                                        @endif
                                                        @if(!auth()->user()->hasRole(['Pengawas', 'pengawas']))
                                                            <li>
                                                                <button wire:click="correctIndex('{{ $timetable->id }}')"
                                                                    class="w-full text-left px-4 py-2 hover:bg-gray-100">
                                                                    <i class="fa-solid fa-check mr-2 text-green-600"></i>
                                                                    Koreksi
                                                                </button>
                                                            </li>
                                                        @endif
                                                        <li>
                                                            <button wire:click="confirmAlert('{{ $timetable->id }}')"
                                                                class="w-full text-left px-4 py-2 hover:bg-gray-100">
                                                                <i
                                                                    class="fa-solid fa-triangle-exclamation mr-2 text-yellow-600"></i>
                                                                Alert
                                                            </button>
                                                        </li>
                                                        <li>
                                                            <a href="{{ route('admin.print.daftar-hadir', $timetable->id) }}"
                                                                target="_blank" class="block px-4 py-2 hover:bg-gray-100">
                                                                <i class="fa-solid fa-file-lines mr-2 text-blue-600"></i>
                                                                Cetak Daftar Hadir
                                                            </a>
                                                        </li>
                                                        <li>
                                                            <a href="{{ route('admin.print.berita-acara', $timetable->id) }}"
                                                                target="_blank" class="block px-4 py-2 hover:bg-gray-100">
                                                                <i class="fa-solid fa-file-signature mr-2 text-green-600"></i>
                                                                Cetak Berita Acara
                                                            </a>
                                                        </li>
                                                        <li>
                                                            <button wire:click="printCard('{{ $timetable->id }}')"
                                                                class="w-full text-left px-4 py-2 hover:bg-gray-100">
                                                                <i class="fa-solid fa-id-card mr-2 text-purple-600"></i>
                                                                Cetak Kartu Peserta
                                                            </button>
                                                        </li>
                                                        <li>
                                                            <button wire:click="syncQuestions('{{ $timetable->id }}')"
                                                                class="w-full text-left px-4 py-2 hover:bg-gray-100">
                                                                <i class="fa-solid fa-rotate mr-2 text-indigo-600"></i>
                                                                Sinkronkan Soal
                                                            </button>
                                                        </li>
                                                        <li>
                                                            <button wire:click="confirmDetail('{{ $timetable->id }}')"
                                                                class="w-full text-left px-4 py-2 hover:bg-gray-100">
                                                                <i class="fa-solid fa-eye mr-2 text-blue-600"></i>
                                                                Detail
                                                            </button>
                                                        </li>
                                                        @if(!auth()->user()->hasRole(['Pengawas', 'pengawas']))
                                                            <li>
                                                                <button wire:click="recalculateScores('{{ $timetable->id }}')"
                                                                    wire:confirm="Apakah Anda yakin ingin menghitung ulang dan memperbarui semua nilai ujian pada jadwal ini?"
                                                                    class="w-full text-left px-4 py-2 hover:bg-indigo-50 text-indigo-700 font-semibold">
                                                                    <i class="fa-solid fa-calculator mr-2 text-indigo-600"></i>
                                                                    Hitung Ulang Nilai
                                                                </button>
                                                            </li>
                                                        @endif
                                                        <li>
                                                            <button wire:click="extraTimeModal('{{ $timetable->id }}')"
                                                                class="w-full text-left px-4 py-2 hover:bg-gray-100">
                                                                <i class="fa-solid fa-clock mr-2 text-blue-600"></i>
                                                                Tambah Waktu
                                                            </button>
                                                        </li>
                                                        @if(!auth()->user()->hasRole(['Pengawas', 'pengawas']))
                                                            <li>
                                                                <button wire:click="openModalSupervisor('{{ $timetable->id }}')"
                                                                    class="w-full text-left px-4 py-2 hover:bg-gray-100">
                                                                    <i class="fa-solid fa-user-shield mr-2 text-indigo-600"></i>
                                                                    Ubah Pengawas
                                                                </button>
                                                            </li>
                                                        @endif
                                                        @if(!auth()->user()->hasRole(['Pengawas', 'pengawas']))
                                                            <li>
                                                                <button wire:click="confirmDelete('{{ $timetable->id }}')"
                                                                    class="w-full text-left px-4 py-2 hover:bg-gray-100 text-red-600">
                                                                    <i class="fa-solid fa-trash mr-2"></i> Hapus
                                                                </button>
                                                            </li>
                                                        @endif
                                                    @endif
                                                </ul>
                                            </div>
                                        </template>
                                    </div>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="12" class="text-center py-4 text-gray-500">
                                Tidak ada data
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <!-- Pagination -->
        <div
            class="px-5 py-4 bg-gray-50 border-t border-gray-200 flex items-center justify-between text-sm text-gray-700">
            <div>
                Menampilkan <span class="font-medium">{{ $timetables->firstItem() }}</span> sampai
                <span class="font-medium">{{ $timetables->lastItem() }}</span> dari
                <span class="font-medium">{{ $timetables->total() }}</span> hasil
            </div>
            <div>
                {{ $timetables->links('vendor.livewire.custom') }}
            </div>
        </div>
    </div>
    @endif
</div>

@push('scripts')
    <script>
        function copyToClipboard(text) {
            navigator.clipboard.writeText(text).then(function () {
                // Tampilkan notifikasi sukses
                const Toast = Swal.mixin({
                    toast: true,
                    position: 'top-end',
                    showConfirmButton: false,
                    timer: 2000,
                    timerProgressBar: true
                });

                Toast.fire({
                    icon: 'success',
                    title: 'Token berhasil disalin!'
                });
            }).catch(function (err) {
                // Fallback untuk browser lama
                const textArea = document.createElement('textarea');
                textArea.value = text;
                document.body.appendChild(textArea);
                textArea.select();
                document.execCommand('copy');
                document.body.removeChild(textArea);

                alert('Token berhasil disalin!');
            });
        }
    </script>
@endpush