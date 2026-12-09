@php
    $pillBase = 'inline-flex items-center gap-1 text-[11px] font-semibold rounded-full px-2 py-0.5';
    $pillNeutral = $pillBase . ' bg-slate-100 text-slate-700 border border-slate-200 dark:bg-white/5 dark:text-slate-200 dark:border-white/10';
    $pillRed = $pillBase . ' border border-red-200 dark:border-red-500/20 ' . $badgeColors['red'];
    $markClass = 'rounded px-0.5 bg-[color-mix(in_srgb,var(--cal-color-amber)_25%,transparent)]';
    $arrow = $isRtl ? '←' : '→';
    $unknownUser = \Illuminate\Support\Js::from(__('dashboard/strings.search_unknown_user'));
    $byLine = '(b) => ' . \Illuminate\Support\Js::from(__('dashboard/strings.search_created_by')) . '.replace(":name", b.creator || ' . $unknownUser . ')'
        . ' + (b.editor && b.editor !== b.creator ? " ' . $arrow . ' " + ' . \Illuminate\Support\Js::from(__('dashboard/strings.search_edited_by')) . '.replace(":name", b.editor) : "")'
        . ' + (b.at ? " · " + b.at : "")';
@endphp
<div class="flex flex-col items-center justify-center h-full w-full pt-6"
     x-data="search"
     @if ($canAudit) x-init="$watch('activeTab', (t, o) => t === 'audit' ? openAudit() : (o === 'audit' && leaveAudit())); activeTab === 'audit' && openAudit()" @endif
     @keydown.escape="selectedResult !== null ? closeSelected() : (auditOpen && (activeTab === 'audit' ? (activeTab = 'search', $dispatch('tab-search-focus')) : showSearch()))"
     @tab-search-focus.window="$nextTick(() => $refs.searchInput?.focus())">

    <div class="w-full max-w-3xl flex flex-wrap items-stretch gap-2 mb-2"
         x-show="activeTab !== 'audit'"
         x-transition:enter="transition-opacity duration-150 ease-in"
         x-transition:enter-start="opacity-0"
         x-transition:enter-end="opacity-100">
    <div class="relative flex-1 min-w-[14rem]">
        <div class="absolute inset-y-0 {{ $isRtl ? 'right-5' : 'left-5' }} flex items-center pointer-events-none">
            <x-heroicon-o-magnifying-glass class="w-5 h-5 text-slate-500"/>
        </div>
        <input type="text"
               x-ref="searchInput"
               x-model="searchQuery"
               @input="invalidateSearch()"
               @input.debounce.500ms="runTyped()"
               @keydown.arrow-down.prevent="selectedResult === null && !auditOpen && moveFocus(1)"
               aria-label="{{ __('dashboard/strings.search_spotlight') }}"
               class="lp-surface w-full {{ $isRtl ? 'pr-14 pl-36' : 'pl-14 pr-36' }} py-4 text-slate-800 dark:text-white placeholder-slate-500 dark:placeholder-slate-500 focus:outline-none focus:ring-1 focus:ring-primary-500/40 text-sm"
               placeholder="{{ __('dashboard/strings.search_spotlight') }}">
        <div class="absolute inset-y-0 {{ $isRtl ? 'left-4' : 'right-4' }} flex items-center pointer-events-none gap-1.5">
            <x-kbd><span class="text-[10px]">⌘</span>K</x-kbd>
        </div>
        <button type="button" x-show="searchQuery.length" x-cloak @click="clearSearch()"
                aria-label="{{ __('dashboard/strings.search_clear') }}"
                class="absolute inset-y-0 end-16 flex items-center text-slate-400 hover:text-slate-600 dark:hover:text-slate-200">
            <x-heroicon-o-x-mark class="w-4 h-4"/>
        </button>
    </div>

    </div>

    @if ($canAudit)
        @php
            $auditLocale = str_replace('_', '-', app()->getLocale());
            $linkAction = __('dashboard/strings.search_link_btn_attach');
            $auditActions = [
                'indirect' => __('dashboard/strings.search_audit_todo_indirect', ['link' => $linkAction]),
                'orphan' => __('dashboard/strings.search_audit_todo_orphan', [
                    'link' => $linkAction,
                    'register' => __('dashboard/strings.search_register'),
                ]),
                'mismatch' => __('dashboard/strings.search_audit_todo_mismatch'),
            ];
        @endphp
        <div class="w-full max-w-7xl mb-3" x-show="auditOpen && selectedResult === null" x-cloak
             x-transition:enter="transition-opacity duration-150 ease-in"
             x-transition:enter-start="opacity-0"
             x-transition:enter-end="opacity-100"
             x-data="{ auditNumber: new Intl.NumberFormat(@js($auditLocale)).format }">
            <div class="space-y-2" @keydown.escape.stop="activeTab === 'audit' ? (activeTab = 'search', $dispatch('tab-search-focus')) : showSearch()">
                <div class="flex flex-wrap items-center gap-2">
                    <h4 class="text-[11px] font-semibold uppercase tracking-wider text-slate-600 dark:text-slate-400 me-2">
                        {{ __('dashboard/strings.search_audit_title') }}
                    </h4>
                    <template x-for="check in auditChecks" :key="check">
                        <button type="button" @click="setAuditCheck(check)"
                                :aria-pressed="auditCheck === check"
                                :class="auditCheck === check ? @js($badgeColors['blue']) : @js($pillNeutral)"
                                class="{{ $pillBase }} focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500"
                                x-text="@js(['indirect' => __('dashboard/strings.search_audit_check_indirect'), 'orphan' => __('dashboard/strings.search_audit_check_orphan'), 'mismatch' => __('dashboard/strings.search_audit_check_mismatch')])[check]"></button>
                    </template>
                    <button type="button" @click="loadAudit(auditCheck)" :disabled="auditLoading"
                            aria-label="{{ __('dashboard/strings.search_audit_refresh') }}"
                            title="{{ __('dashboard/strings.search_audit_refresh') }}"
                            class="ms-auto rounded-md border lp-divider lp-surface-hover p-1.5 text-slate-500 dark:text-slate-400 disabled:opacity-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500">
                        <x-heroicon-o-arrow-path class="w-3.5 h-3.5" ::class="auditLoading && 'animate-spin'"/>
                    </button>
                </div>

                <p class="text-[11px] leading-relaxed text-slate-500 dark:text-slate-400"
                   x-text="[
                       @js(['indirect' => __('dashboard/strings.search_audit_hint_indirect'), 'orphan' => __('dashboard/strings.search_audit_hint_orphan'), 'mismatch' => __('dashboard/strings.search_audit_hint_mismatch')])[auditCheck],
                       @js($auditActions)[auditCheck],
                       @js(__('dashboard/strings.search_audit_hint_latest')).replace(':n', auditNumber(auditLimit ?? {{ $auditLimit }}))
                   ].join(' ')"></p>

                <div x-show="auditLoading" class="lp-surface px-3 py-2 animate-pulse space-y-2">
                    <x-loading-skeleton class="h-3 rounded w-1/4" />
                    <template x-for="i in 3" :key="i">
                        <x-loading-skeleton class="h-7 rounded w-full" />
                    </template>
                </div>

                <div x-show="auditError" class="flex items-center gap-2 text-sm text-red-600 dark:text-red-400">
                    <x-heroicon-o-exclamation-triangle class="w-4 h-4 flex-shrink-0"/>
                    <span>{{ __('dashboard/strings.search_audit_load_error') }}</span>
                    <button type="button" @click="loadAudit(auditCheck)" class="ms-auto text-xs underline">
                        {{ __('dashboard/strings.search_chain_retry') }}
                    </button>
                </div>

                <p x-show="auditDone && auditUnavailable" class="text-sm text-slate-600 dark:text-slate-400"
                   x-text="auditForbidden ? @js(__('dashboard/strings.search_audit_forbidden')) : @js(__('dashboard/strings.search_audit_unavailable'))"></p>

                <p x-show="auditDone && !auditUnavailable && auditRows.length === 0" class="text-sm text-slate-600 dark:text-slate-400"
                   x-text="auditWindowEnded ? @js(__('dashboard/strings.search_audit_partial_empty')) : @js(__('dashboard/strings.search_audit_empty'))"></p>

                <p x-show="auditRows.length" x-cloak class="text-sm font-semibold text-slate-800 dark:text-white"
                   x-text="choice(auditCheck === 'orphan' ? @js(__('dashboard/strings.search_audit_summary_records')) : @js(__('dashboard/strings.search_audit_summary_orders')), auditRows.length, auditNumber(auditRows.length))"></p>

                <div class="space-y-2" x-show="auditRows.length">
                    <template x-for="g in auditGroups()" :key="g.key">
                        <div class="lp-surface px-3 py-2">
                            <div class="flex items-center gap-2 rounded-md focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500"
                                 :class="g.open && ['cursor-pointer', auditVisited === g.open.type + ':' + g.open.id && 'ring-2 ring-primary-500']"
                                 :data-card="g.open ? '' : null"
                                 :data-key="g.open ? g.open.type + ':' + g.open.id : null"
                                 :tabindex="g.open ? 0 : null"
                                 :role="g.open ? 'button' : null"
                                 @click="g.open && openAuditRow(g.open)"
                                 @keydown.enter="g.open && openAuditRow(g.open)"
                                 @keydown.space.prevent="g.open && openAuditRow(g.open)"
                                 @keydown.arrow-down.prevent="g.open && moveFocus(1)"
                                 @keydown.arrow-up.prevent="g.open && moveFocus(-1)">
                                <span class="w-2.5 h-2.5 rounded-full flex-shrink-0 bg-yellow-500"></span>
                                <span class="flex-shrink-0" :class="@js($entryColors)[g.head.color]">
                                    @foreach ($icons as $icon)
                                        <template x-if="g.head.icon === '{{ $icon }}'">
                                            <x-dynamic-component :component="'heroicon-o-' . $icon" class="w-4 h-4"/>
                                        </template>
                                    @endforeach
                                </span>
                                <span class="text-xs font-semibold truncate text-slate-800 dark:text-white" x-text="g.head.name || g.head.identifier"></span>
                                <template x-if="g.head.contract">
                                    <span class="{{ $pillNeutral }}" title="{{ __('dashboard/strings.search_contract') }}">
                                        <x-heroicon-o-document-text class="w-3 h-3"/>
                                        <span x-text="g.head.contract"></span>
                                    </span>
                                </template>
                                <span x-show="g.head.status" x-cloak
                                      class="{{ $pillBase }}"
                                      :class="@js($statusBadges)[g.head.status_en] || @js($badgeColors['slate'])">
                                    <span class="w-1.5 h-1.5 rounded-full bg-current"></span>
                                    <span x-text="g.head.status"></span>
                                </span>
                                <span x-show="g.head.created" x-cloak class="text-[10px] text-slate-400" x-text="g.head.created"></span>
                                <span x-show="g.open && auditVisited === g.open.type + ':' + g.open.id" x-cloak
                                      class="{{ $pillBase }} {{ $badgeColors['blue'] }}">
                                    <x-heroicon-o-eye class="w-3 h-3"/>
                                    {{ __('dashboard/strings.search_audit_last_opened') }}
                                </span>
                                <span class="ms-auto text-[10px] text-slate-400 tabular-nums"
                                      x-text="choice(@js(__('dashboard/strings.search_record_count')), g.count, auditNumber(g.count))"></span>
                            </div>

                            <div class="flex flex-col gap-1 mt-1.5">
                                <template x-for="rec in g.items" :key="rec.type + ':' + rec.id">
                                    <div class="flex w-full flex-wrap items-center gap-1.5">
                                        <button type="button" data-card
                                                :data-key="rec.type + ':' + rec.id"
                                                :title="g.open ? @js(__('dashboard/strings.search_audit_open_order')) : null"
                                                :aria-label="g.open ? @js(__('dashboard/strings.search_audit_open_order')) + ': ' + (rec.name || rec.identifier) : null"
                                                :class="auditVisited === rec.type + ':' + rec.id && 'ring-2 ring-primary-500'"
                                                @click.stop="openAuditStrip(g, rec)"
                                                @keydown.enter.stop
                                                @keydown.arrow-down.prevent="moveFocus(1)"
                                                @keydown.arrow-up.prevent="moveFocus(-1)"
                                                class="inline-flex flex-1 flex-wrap items-center gap-1.5 rounded-md border lp-divider lp-surface-hover px-2 py-1 text-xs min-w-0 text-start focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500">
                                            <span class="flex-shrink-0" :class="@js($entryColors)[rec.color]">
                                                @foreach ($icons as $icon)
                                                    <template x-if="rec.icon === '{{ $icon }}'">
                                                        <x-dynamic-component :component="'heroicon-o-' . $icon" class="w-3.5 h-3.5"/>
                                                    </template>
                                                @endforeach
                                            </span>
                                            <span class="font-semibold text-slate-700 dark:text-slate-200 truncate max-w-[24rem]" x-text="rec.name || rec.identifier"></span>
                                            <template x-if="rec.contract">
                                                <span class="{{ $pillNeutral }}" title="{{ __('dashboard/strings.search_contract') }}">
                                                    <x-heroicon-o-document-text class="w-3 h-3"/>
                                                    <span x-text="rec.contract"></span>
                                                </span>
                                            </template>
                                            <span x-show="rec.status" x-cloak
                                                  class="{{ $pillBase }}"
                                                  :class="@js($statusBadges)[rec.status_en] || @js($badgeColors['slate'])">
                                                <span class="w-1.5 h-1.5 rounded-full bg-current"></span>
                                                <span x-text="rec.status"></span>
                                            </span>
                                            <template x-for="diff in (rec.diffs || [])" :key="diff">
                                                <span class="{{ $pillRed }} !whitespace-normal">
                                                    <x-heroicon-o-exclamation-triangle class="w-3 h-3 shrink-0"/>
                                                    <span dir="auto" x-text="diff"></span>
                                                </span>
                                            </template>
                                            <span x-show="rec.created" x-cloak class="text-[10px] text-slate-400" x-text="rec.created"></span>
                                            <span x-show="auditVisited === rec.type + ':' + rec.id" x-cloak
                                                  class="{{ $pillBase }} {{ $badgeColors['blue'] }}">
                                                <x-heroicon-o-eye class="w-3 h-3"/>
                                                {{ __('dashboard/strings.search_audit_last_opened') }}
                                            </span>
                                        </button>
                                        <a x-show="rec.register_url" x-cloak :href="rec.register_url" target="_blank" rel="noopener noreferrer"
                                           class="ms-auto shrink-0 self-center text-[11px] font-semibold underline text-primary-600 dark:text-primary-300">
                                            {{ __('dashboard/strings.search_register') }}
                                        </a>
                                        <span class="ms-auto shrink-0 self-center" x-show="g.open && auditCheck === 'indirect'" x-cloak>
                                            <span class="{{ $pillBase }} {{ $badgeColors['yellow'] }}"
                                                  title="{{ __('dashboard/strings.search_indirect_tip') }}">
                                                <x-heroicon-o-link-slash class="w-3 h-3"/>
                                                {{ __('dashboard/strings.search_tag_indirect') }}
                                            </span>
                                        </span>
                                    </div>
                                </template>
                                <span x-show="g.more > 0" x-cloak class="ms-auto text-[10px] text-slate-400 tabular-nums"
                                      x-text="@js(__('dashboard/strings.search_audit_more')).replace(':n', auditNumber(g.more))"></span>
                            </div>
                        </div>
                    </template>
                </div>

                <p x-show="auditCapped && auditRows.length" class="text-xs text-slate-500 dark:text-slate-400 flex items-center gap-1.5">
                    <x-heroicon-o-information-circle class="w-4 h-4 flex-shrink-0"/>
                    <span x-text="@js(__('dashboard/strings.search_audit_capped')).replace(':n', auditNumber(auditRows.length))"></span>
                </p>

                <p x-show="auditWindowEnded && auditRows.length" class="text-xs text-slate-500 dark:text-slate-400 flex items-center gap-1.5">
                    <x-heroicon-o-information-circle class="w-4 h-4 flex-shrink-0"/>
                    {{ __('dashboard/strings.search_audit_truncated') }}
                </p>

                <p x-show="auditDone && !auditError && auditChecked.length" class="text-[11px] text-slate-500 dark:text-slate-400"
                   x-text="@js(__('dashboard/strings.search_audit_checked')).replace(':types', auditChecked.join(@js($isRtl ? '، ' : ', ')))"></p>
            </div>
        </div>
    @endif

    <p class="text-[11px] text-slate-400 mb-4" x-show="(results.length > 0 && !auditOpen) || selectedResult !== null">{{ __('dashboard/strings.search_hint') }}</p>

    <div x-show="selectedResult !== null && !chainLoading && chain.length > 0"
         x-transition:enter="transition ease-out duration-150"
         x-transition:enter-start="opacity-0 -translate-y-1"
         x-transition:enter-end="opacity-100 translate-y-0"
         class="lp-surface flex flex-wrap items-center justify-center gap-y-4 mb-5 w-full max-w-7xl py-4 px-6">

        <template x-for="stage in breadcrumbStages()" :key="stage.key">
            <div class="flex items-center">
                <div class="relative z-10 flex items-center gap-2 px-3 py-1.5 rounded-full border shadow-sm"
                     :class="@js($stageStateClasses)[stage.state]">
                    <x-heroicon-s-check-circle class="w-4 h-4" x-show="stage.state === 'completed'"/>
                    <x-heroicon-s-minus-circle class="w-4 h-4" x-show="stage.state === 'partial'"/>
                    <x-heroicon-s-x-circle class="w-4 h-4" x-show="stage.state === 'missing'"/>
                    <div class="w-2 h-2 rounded-full border border-current opacity-50" x-show="stage.state === 'upcoming'"></div>
                    <span class="text-[10px] font-bold uppercase tracking-widest leading-none whitespace-nowrap" x-text="stage.label"></span>
                </div>

                <div x-show="!stage.isLast" class="h-1 w-4 sm:w-8 -mx-1 sm:-mx-2 z-0 transition-colors duration-150"
                     :class="@js($stageLineClasses)[stage.state]"></div>
            </div>
        </template>
    </div>

    <div x-show="isSearching && !auditOpen" class="grid grid-cols-2 gap-4 w-full max-w-3xl">
        <template x-for="i in 2" :key="i">
            <div class="lp-surface p-4 h-24 animate-pulse">
                <div class="flex flex-col justify-center h-full gap-3">
                    <x-loading-skeleton class="h-4 rounded w-1/2" />
                    <x-loading-skeleton class="h-3 rounded w-1/3" />
                </div>
            </div>
        </template>
    </div>

    <div x-show="byUser !== null && selectedResult === null && results.length > 0 && !auditOpen"
         x-cloak
         class="lp-surface mb-3 w-full max-w-3xl px-4 py-2 text-sm text-primary-600 dark:text-primary-300 flex items-center gap-2">
        <x-heroicon-o-user-circle class="w-4 h-4 flex-shrink-0 text-primary-400"/>
        <span>{{ __('dashboard/strings.search_by_user') }}&#32;<strong x-text="byUser?.name"></strong></span>
    </div>

    <div x-show="!isSearching && results.length > 0 && selectedResult === null && !auditOpen"
         class="flex flex-col gap-6 w-full max-w-3xl">
        <template x-for="g in groups()" :key="g.key">
            <div>
                <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-600 dark:text-slate-400 mb-2 px-1"
                   x-text="@js(__('dashboard/strings.search_groups'))[g.key]"></p>
                <div class="grid grid-cols-2 gap-4">
                    <template x-for="result in g.items" :key="result.type + ':' + result.id">
                        <div data-card tabindex="0" role="button"
                             :data-key="result.type + ':' + result.id"
                             class="lp-surface lp-surface-hover p-4 cursor-pointer focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500"
                             @click="selectResult(result)"
                             @keydown.enter="selectResult(result)"
                             @keydown.space.prevent="selectResult(result)"
                             @keydown.arrow-down.prevent="moveFocus(1)"
                             @keydown.arrow-up.prevent="moveFocus(-1)">
                            <div class="flex items-center gap-2">
                                <span class="flex-shrink-0" :class="@js($textColors)[result.color]">
                                    @foreach ($icons as $icon)
                                        <template x-if="result.icon === '{{ $icon }}'">
                                            <x-dynamic-component :component="'heroicon-o-' . $icon" class="w-4 h-4"/>
                                        </template>
                                    @endforeach
                                </span>
                                <span class="text-slate-800 dark:text-white font-semibold text-sm truncate">
                                    <template x-for="(p, pi) in marks(result.title)" :key="pi"><mark class="text-inherit" :class="p.m ? @js($markClass) : 'bg-transparent'" x-text="p.t"></mark></template>
                                </span>
                                <template x-if="result.progress > 0">
                                    <span class="ms-auto tabular-nums text-[10px] font-bold px-1 py-0.5 rounded-md"
                                          :class="@js($badgeColors)[result.color]"
                                          x-text="result.progress + '%'"></span>
                                </template>
                            </div>

                            <div class="flex flex-wrap items-center gap-2 mt-1">
                                <span class="text-slate-500 dark:text-slate-400 text-xs" x-text="result.subtitle"></span>
                                <template x-if="result.contract">
                                    <span class="{{ $pillNeutral }}" title="{{ __('dashboard/strings.search_contract') }}">
                                        <x-heroicon-o-document-text class="w-3 h-3"/>
                                        <span>
                                            <template x-for="(p, pi) in marks(result.contract)" :key="pi"><mark class="text-inherit" :class="p.m ? @js($markClass) : 'bg-transparent'" x-text="p.t"></mark></template>
                                        </span>
                                    </span>
                                </template>
                                <span x-show="result.status" x-cloak
                                      class="{{ $pillBase }}"
                                      :class="@js($statusBadges)[result.status_en] || @js($badgeColors['slate'])">
                                    <span class="w-1.5 h-1.5 rounded-full bg-current"></span>
                                    <span x-text="result.status"></span>
                                </span>
                                <span x-show="result.exact" x-cloak class="{{ $pillBase }} {{ $badgeColors['blue'] }}">
                                    <x-heroicon-o-check-badge class="w-3 h-3"/>
                                    {{ __('dashboard/strings.search_exact') }}
                                </span>
                                <span x-show="result.no_ro" x-cloak class="{{ $pillBase }} {{ $badgeColors['yellow'] }}">
                                    <x-heroicon-o-link-slash class="w-3 h-3"/>
                                    {{ __('dashboard/strings.search_groups.unregistered') }}
                                </span>
                                <a x-show="result.register_url" x-cloak :href="result.register_url"
                                   @click.stop @keydown.enter.stop @keydown.space.stop
                                   class="text-[11px] font-semibold underline text-primary-600 dark:text-primary-300">
                                    {{ __('dashboard/strings.search_register') }}
                                </a>
                            </div>

                            <template x-if="result.by">
                                <p class="mt-2 text-[10px] text-slate-500 dark:text-slate-400" x-text="({{ $byLine }})(result.by)"></p>
                            </template>

                            <template x-if="result.matched?.length">
                                <div class="flex flex-wrap items-center gap-1.5 mt-2">
                                    <span class="text-[10px] text-slate-400">{{ __('dashboard/strings.search_matched_in') }}</span>
                                    <template x-for="m in result.matched" :key="m.type + ':' + m.id">
                                        <span class="inline-flex items-center gap-1 text-[10px] rounded-md px-1.5 py-0.5"
                                              :class="m.mismatch?.length ? 'bg-red-50 text-red-700 dark:bg-red-500/10 dark:text-red-300' : 'bg-slate-100 dark:bg-white/5 text-slate-700 dark:text-slate-200'"
                                              :title="m.mismatch?.length ? @js(__('dashboard/strings.search_mismatch_chip')).replace(':kinds', m.mismatch.map(k => @js(__('dashboard/strings.search_kinds'))[k]).join(' / ')) : null">
                                            <x-heroicon-o-exclamation-triangle x-show="m.mismatch?.length" x-cloak class="w-3 h-3 shrink-0"/>
                                            @foreach ($icons as $icon)
                                                <template x-if="m.icon === '{{ $icon }}'">
                                                    <x-dynamic-component :component="'heroicon-o-' . $icon" class="w-3 h-3"/>
                                                </template>
                                            @endforeach
                                            <span>
                                                <template x-for="(p, pi) in marks(m.title)" :key="pi"><mark class="text-inherit" :class="p.m ? @js($markClass) : 'bg-transparent'" x-text="p.t"></mark></template>
                                            </span>
                                        </span>
                                    </template>
                                </div>
                            </template>
                        </div>
                    </template>
                </div>
                <p x-show="g.more" x-cloak class="mt-3 px-1 text-xs text-slate-500 dark:text-slate-400 flex items-center gap-1.5">
                    <x-heroicon-o-information-circle class="w-4 h-4 flex-shrink-0"/>
                    {{ __('dashboard/strings.search_refine') }}
                </p>
            </div>
        </template>
    </div>

    <div x-show="selectedResult !== null" x-cloak x-ref="chainBox" tabindex="-1" class="w-full max-w-7xl focus:outline-none">

        <div class="flex items-center gap-3 mb-4">
            <button @click="closeSelected()"
                    class="lp-surface lp-surface-hover rounded-xl px-3 py-2 text-slate-600 dark:text-slate-400 hover:text-slate-900 dark:hover:text-white text-xs font-semibold flex items-center gap-1.5">
                <x-heroicon-o-chevron-left class="w-3.5 h-3.5 {{ $isRtl ? 'rotate-180' : '' }}"/>
                {{ __('dashboard/strings.search_back') }}
            </button>
            <span class="text-xs text-slate-600 dark:text-slate-500 font-medium uppercase tracking-wider" x-text="selectedResult?.subtitle"></span>
            <div class="ms-auto flex items-center gap-2">
                <button type="button" x-ref="linkBtn" x-show="canLink" x-cloak
                        @click="toggleLink()"
                        :aria-expanded="linkOpen"
                        :disabled="linkBusy"
                        aria-label="{{ __('dashboard/strings.search_link_btn_attach') }}"
                        class="lp-surface lp-surface-hover rounded-xl px-3 py-2 text-slate-600 dark:text-slate-400 hover:text-slate-900 dark:hover:text-white text-xs font-semibold flex items-center gap-1.5 disabled:opacity-50">
                    <x-heroicon-o-plus class="w-3.5 h-3.5"/>
                    {{ __('dashboard/strings.search_link_btn_attach') }}
                </button>
                <a x-show="registerUrl" x-cloak :href="registerUrl" target="_blank" rel="noopener noreferrer"
                   class="lp-surface lp-surface-hover rounded-xl px-3 py-2 text-slate-600 dark:text-slate-400 hover:text-slate-900 dark:hover:text-white text-xs font-semibold flex items-center gap-1.5">
                    <x-heroicon-o-plus class="w-3.5 h-3.5"/>
                    {{ __('dashboard/strings.search_register') }}
                </a>
            </div>
        </div>

        <div x-show="canLink && linkOpen" x-cloak class="lp-surface p-3 mb-3 space-y-2"
             @keydown.escape.stop="closeLink()">
            <div class="flex flex-wrap items-center gap-2">
                <select x-model="linkType" @change="invalidateLink(); searchLink()" :disabled="linkBusy"
                        aria-label="{{ __('dashboard/strings.search_link_picker_stage') }}"
                        class="rounded-md border lp-divider bg-transparent px-2 py-1.5 text-xs text-slate-700 dark:text-slate-200 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500">
                    <template x-for="t in linkTypes" :key="t">
                        <option :value="t" x-text="breadcrumb[t]?.label || t" class="text-slate-800"></option>
                    </template>
                </select>
                <input type="text" x-ref="linkInput" x-model="linkQuery" :disabled="linkBusy"
                       @input="invalidateLink()"
                       @input.debounce.400ms="searchLink()"
                       aria-label="{{ __('dashboard/strings.search_link_picker_placeholder') }}"
                       placeholder="{{ __('dashboard/strings.search_link_picker_placeholder') }}"
                       class="flex-1 min-w-[12rem] rounded-md border lp-divider bg-transparent px-2 py-1.5 text-xs text-slate-800 dark:text-white placeholder-slate-500 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500">
                <button type="button" @click="closeLink()"
                        aria-label="{{ __('dashboard/strings.search_link_picker_close') }}"
                        class="rounded-md border lp-divider lp-surface-hover p-1.5 text-slate-500 dark:text-slate-400 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500">
                    <x-heroicon-o-x-mark class="w-3.5 h-3.5"/>
                </button>
            </div>
            <div class="flex flex-wrap items-center gap-1.5" aria-live="polite">
                <template x-for="r in linkCandidates()" :key="r.type + ':' + r.id">
                    <button type="button" @click="link('attach', r.type, r.id)" :disabled="linkBusy"
                            class="inline-flex items-center gap-1.5 rounded-md border lp-divider lp-surface-hover px-2 py-1 text-xs text-slate-700 dark:text-slate-200 disabled:opacity-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500">
                        <x-heroicon-o-link class="w-3 h-3"/>
                        <span class="font-semibold truncate max-w-[14rem]" x-text="r.title"></span>
                        <span class="text-[10px] text-slate-500 dark:text-slate-400" x-text="r.subtitle"></span>
                    </button>
                </template>
                <span x-show="!linkSearching && linkQuery.trim().length >= 2 && linkCandidates().length === 0" x-cloak
                      class="text-[11px] text-slate-500 dark:text-slate-400">{{ __('dashboard/strings.search_link_picker_empty') }}</span>
            </div>
        </div>

        <p aria-live="polite" x-ref="linkMsg" tabindex="-1" class="px-1 text-xs focus:outline-none"
           :class="!linkMessage ? 'sr-only' : (linkMessage.ok ? 'mb-3 text-green-600 dark:text-green-400' : 'mb-3 text-red-600 dark:text-red-400')"
           x-text="!linkMessage ? '' : linkMessage.ok
               ? (linkMessage.kind === 'attach' ? @js(__('dashboard/strings.search_link_picker_linked')) : @js(__('dashboard/strings.search_link_picker_unlinked')))
               : (linkMessage?.text || @js(__('dashboard/strings.search_chain_error')))"></p>

        <div class="lp-surface p-5 mb-3">
            <div class="flex items-center justify-between mb-4 gap-4">
                <div class="flex items-center gap-3 min-w-0">
                    <div class="w-12 h-12 rounded-lg flex items-center justify-center flex-shrink-0"
                         :class="selectedResult?.theme">
                        @foreach ($icons as $icon)
                            <template x-if="selectedResult?.icon === '{{ $icon }}'">
                                <x-dynamic-component :component="'heroicon-o-' . $icon" class="w-6 h-6"/>
                            </template>
                        @endforeach
                    </div>
                    <div class="min-w-0">
                        <h3 class="text-slate-800 dark:text-white font-bold text-lg leading-tight" x-text="selectedResult?.title"></h3>
                        <p class="text-slate-500 dark:text-slate-400 text-xs mt-0.5" x-text="selectedResult?.subtitle"></p>
                    </div>
                </div>

                <template x-if="(selectedResult?.progress || 0) > 0">
                    <div class="relative w-14 h-14 flex items-center justify-center flex-shrink-0">
                        <svg class="w-14 h-14 transform -rotate-90">
                            <circle cx="28" cy="28" r="22" stroke="currentColor" class="text-slate-200 dark:text-white/10" stroke-width="3" fill="none"/>
                            <circle cx="28" cy="28" r="22" stroke="currentColor"
                                    :class="@js($progressColors)[selectedResult?.color]"
                                    stroke-width="3" fill="none"
                                    :stroke-dasharray="Cl"
                                    :stroke-dashoffset="getOffsetL(selectedResult?.progress || 0)"
                                    class="transition-all duration-500"/>
                        </svg>
                        <span class="absolute text-[11px] text-slate-800 dark:text-white font-bold tabular-nums" x-text="(selectedResult?.progress || 0) + '%'"></span>
                    </div>
                </template>
            </div>

            <div x-show="anchorDetails.length > 0"
                 class="grid grid-cols-2 gap-2 border-t border-slate-200 dark:border-white/5 pt-4">
                <template x-for="d in anchorDetails" :key="d.label">
                    <div class="bg-slate-50 dark:bg-white/[0.04] rounded-lg px-3 py-2">
                        <p class="text-[10px] text-slate-500 dark:text-slate-500 uppercase tracking-wider font-semibold mb-0.5" x-text="d.label"></p>
                        <p class="text-sm text-slate-700 dark:text-slate-200 font-medium truncate" x-text="d.value"></p>
                    </div>
                </template>
            </div>
            <div x-show="chainLoading && anchorDetails.length === 0"
                 class="grid grid-cols-2 gap-2 border-t border-slate-200 dark:border-white/5 pt-4">
                <template x-for="i in 2" :key="i">
                    <x-loading-skeleton class="h-12 rounded-lg" />
                </template>
            </div>
        </div>

        <a :href="selectedResult?.url" target="_blank" rel="noopener noreferrer" x-show="!chainMissing"
           class="lp-surface lp-surface-hover flex items-center justify-center gap-2 w-full px-4 py-3 mb-3 text-primary-600 dark:text-primary-300 hover:text-primary-800 dark:hover:text-white text-sm font-semibold group">
            <x-heroicon-o-pencil-square class="w-4 h-4"/>
            {{ __('dashboard/strings.search_edit_record') }}
            <x-heroicon-o-arrow-top-right-on-square class="w-3.5 h-3.5 opacity-50 group-hover:opacity-100 transition-opacity {{ $isRtl ? 'rotate-90' : '' }}"/>
        </a>

        <div class="mt-3" x-cloak>
            <div class="flex flex-wrap items-center gap-3 mb-3 px-1"
                 x-data="{ get s() { return summary() } }">
                <h4 class="text-[11px] font-semibold uppercase tracking-wider text-slate-600 dark:text-slate-400">
                    {{ __('dashboard/strings.search_chain_title') }}
                </h4>
                <span x-show="reference?.contract" x-cloak class="{{ $pillNeutral }}" title="{{ __('dashboard/strings.search_contract') }}">
                    <x-heroicon-o-document-text class="w-3 h-3"/>
                    <span x-text="reference?.contract"></span>
                </span>
                <span x-show="reference?.currency" x-cloak class="{{ $pillNeutral }}" title="{{ __('dashboard/strings.search_currency') }}">
                    <x-heroicon-o-banknotes class="w-3 h-3"/>
                    <span x-text="reference?.currency"></span>
                </span>
                <span x-show="reference?.seller" x-cloak class="{{ $pillNeutral }}" title="{{ __('dashboard/strings.search_seller') }}">
                    <x-heroicon-o-building-office class="w-3 h-3"/>
                    <span x-text="reference?.seller"></span>
                </span>
                <template x-if="reference?.others?.length">
                    <span class="flex flex-wrap items-center gap-1.5">
                        <span class="text-[10px] text-slate-400">{{ __('dashboard/strings.search_also_in') }}</span>
                        <template x-for="o in reference.others" :key="o.id">
                            <button type="button"
                                    @click="selectResult({ type: 'registeredOrder', id: o.id, title: o.identifier, icon: 'document-check', url: o.url })"
                                    :aria-label="o.identifier"
                                    class="inline-flex items-center gap-1 text-[10px] font-semibold rounded-md border lp-divider lp-surface-hover px-1.5 py-0.5 text-slate-700 dark:text-slate-200">
                                <x-heroicon-o-document-check class="w-3 h-3"/>
                                <span x-text="o.identifier"></span>
                            </button>
                        </template>
                    </span>
                </template>
                <template x-if="!chainLoading && !chainError && chain.length">
                    <span class="flex flex-wrap items-center gap-3">
                        <span class="text-xs text-slate-500 dark:text-slate-400 tabular-nums"
                              x-text="@js(__('dashboard/strings.search_stage_summary')).replace(':n', s.stages).replace(':total', s.total) + ' · ' + choice(@js(__('dashboard/strings.search_record_count')), s.records)"></span>
                        <span x-show="s.indirect" class="{{ $pillBase }} {{ $badgeColors['yellow'] }}">
                            <x-heroicon-o-link-slash class="w-3 h-3"/>
                            <span x-text="choice(@js(__('dashboard/strings.search_indirect_count')), s.indirect)"></span>
                        </span>
                        <template x-for="m in s.mismatches" :key="m.kind">
                            <span class="{{ $pillRed }}">
                                <x-heroicon-o-exclamation-triangle class="w-3 h-3"/>
                                <span x-text="choice(@js(__('dashboard/strings.search_mismatch'))[m.kind], m.n)"></span>
                            </span>
                        </template>
                        <span x-show="s.consistent" class="{{ $pillBase }} {{ $badgeColors['green'] }}">
                            <x-heroicon-s-check-circle class="w-3 h-3"/>
                            {{ __('dashboard/strings.search_consistent') }}
                        </span>
                    </span>
                </template>
            </div>

            <div x-show="chainLoading" class="lp-surface p-4 animate-pulse space-y-3">
                <x-loading-skeleton class="h-3 rounded w-1/4" />
                <x-loading-skeleton class="h-8 rounded w-2/3" />
                <x-loading-skeleton class="h-8 rounded w-1/2" />
            </div>

            <div x-show="chainError" class="lp-surface p-3 flex items-center gap-2 text-sm text-red-600 dark:text-red-400">
                <x-heroicon-o-exclamation-triangle class="w-4 h-4 flex-shrink-0"/>
                <span>{{ __('dashboard/strings.search_chain_error') }}</span>
                <button type="button" @click="selectResult(selectedResult)"
                        class="ms-auto text-xs underline text-red-600 dark:text-red-400">
                    {{ __('dashboard/strings.search_chain_retry') }}
                </button>
            </div>

            <template x-if="!chainLoading && !chainError && chain.length">
                <div class="space-y-1.5">
                    <template x-for="entry in chain" :key="entry.key">
                        <div class="lp-surface px-3 py-2">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="w-2.5 h-2.5 rounded-full flex-shrink-0"
                                      :class="entry.attached ? 'bg-green-500' : 'bg-slate-300 dark:bg-slate-600'"
                                      :title="entry.attached ? @js(__('dashboard/strings.search_chain_attached')) : @js(__('dashboard/strings.search_chain_none'))"></span>
                                <span class="flex-shrink-0"
                                      :class="entry.attached ? @js($entryColors)[entry.color] : 'text-slate-400 dark:text-slate-500'">
                                    @foreach ($icons as $icon)
                                        <template x-if="entry.icon === '{{ $icon }}'">
                                            <x-dynamic-component :component="'heroicon-o-' . $icon" class="w-4 h-4"/>
                                        </template>
                                    @endforeach
                                </span>
                                <span class="text-xs font-semibold truncate"
                                      :class="entry.attached ? 'text-slate-800 dark:text-white' : 'text-slate-500 dark:text-slate-400'"
                                      x-text="entry.label"></span>
                                <span class="ms-auto max-sm:basis-full text-[10px] text-slate-400 tabular-nums"
                                      x-show="entry.attached && entry.truncated"
                                      x-text="@js(__('dashboard/strings.search_more_than')).replace(':n', entry.count ?? entry.records.length)"></span>
                                <span class="ms-auto text-[10px] text-slate-400"
                                      x-show="!entry.attached">{{ __('dashboard/strings.search_chain_none') }}</span>
                            </div>

                            <div class="flex flex-col gap-2 mt-2" x-show="entry.attached">
                                <template x-for="rec in entry.records" :key="rec.id + ':' + rec.tag">
                                    <div class="flex w-full flex-wrap items-center gap-1.5"
                                         x-data="{ k: entry.key + ':' + rec.id }">
                                        <a :href="rec.url" target="_blank" rel="noopener noreferrer"
                                           :class="rec.opened && 'ring-2 ring-primary-500'"
                                           class="inline-flex flex-1 flex-wrap items-center gap-1.5 rounded-md border lp-divider lp-surface-hover px-2 py-1 text-xs min-w-0">
                                            <span class="font-semibold text-slate-700 dark:text-slate-200 truncate max-w-[12rem]" x-text="rec.identifier"></span>
                                            <span class="tabular-nums text-[10px] font-bold px-1 py-0.5 rounded-md"
                                                  :title="@js(__('dashboard/strings.search_chain_completion'))"
                                                  :class="@js($badgeColors)[entry.color]"
                                                  x-text="rec.progress + '%'"></span>
                                            <template x-for="m in Object.entries(rec.mismatch || {}).filter(e => e[1])" :key="m[0]">
                                                <span class="{{ $pillRed }}"
                                                      :title="@js(__('dashboard/strings.search_mismatch_tip')).replace(':kind', @js(__('dashboard/strings.search_kinds'))[m[0]]).replace(':value', () => m[1]).replace(':pipe', () => reference?.[m[0]] ?? '')">
                                                    <x-heroicon-o-exclamation-triangle class="w-3 h-3"/>
                                                    <span x-text="@js(__('dashboard/strings.search_mismatch_inline')).replace(':kind', @js(__('dashboard/strings.search_kinds'))[m[0]]).replace(':value', () => m[1]).replace(':pipe', () => reference?.[m[0]] ?? '')"></span>
                                                </span>
                                            </template>
                                            <template x-if="rec.statuses[0]?.value">
                                                <span class="{{ $pillBase }}"
                                                      :title="rec.statuses[0].label + ': ' + rec.statuses[0].value"
                                                      :class="@js($statusBadges)[rec.statuses[0].en] || @js($badgeColors['slate'])">
                                                    <span class="w-1.5 h-1.5 rounded-full bg-current"></span>
                                                    <span x-text="rec.statuses[0].value"></span>
                                                </span>
                                            </template>
                                            <span x-show="rec.opened" x-cloak class="{{ $pillBase }} {{ $badgeColors['blue'] }}">
                                                <x-heroicon-o-eye class="w-3 h-3"/>
                                                {{ __('dashboard/strings.search_opened') }}
                                            </span>
                                            <span x-show="rec.tag === 'indirect' && rec.via" x-cloak
                                                  class="text-[10px] text-slate-500 dark:text-slate-400 whitespace-nowrap" x-text="rec.via"></span>
                                            <template x-for="ex in rec.extras" :key="ex.label">
                                                <span x-show="ex.value"
                                                      class="inline-flex items-center gap-1 text-[10px] rounded-md px-1.5 py-0.5 bg-slate-100 dark:bg-white/5">
                                                    <span class="text-slate-400" x-text="ex.label + ':'"></span>
                                                    <span class="font-semibold text-slate-700 dark:text-slate-200" x-text="ex.value"></span>
                                                </span>
                                            </template>
                                            <template x-for="s in rec.statuses.slice(1)" :key="s.label">
                                                <span class="inline-flex items-center gap-1 text-[10px] rounded-md px-1.5 py-0.5 border lp-divider">
                                                    <span class="text-slate-400" x-text="s.label + ':'"></span>
                                                    <span class="font-medium text-slate-700 dark:text-slate-200" x-text="s.value || '—'"></span>
                                                </span>
                                            </template>
                                        </a>

                                        <span class="ms-auto shrink-0 self-center flex items-center gap-1.5" x-show="rec.tag === 'direct' || rec.tag === 'indirect'">
                                        <span x-show="rec.tag === 'direct'" class="{{ $pillBase }} {{ $badgeColors['green'] }}"
                                              title="{{ __('dashboard/strings.search_direct_tip') }}">
                                            <x-heroicon-o-link class="w-3 h-3"/>
                                            {{ __('dashboard/strings.search_tag_direct') }}
                                        </span>
                                        <span x-show="rec.tag === 'indirect'" x-cloak class="{{ $pillBase }} {{ $badgeColors['yellow'] }}"
                                              title="{{ __('dashboard/strings.search_indirect_tip') }}">
                                            <x-heroicon-o-link-slash class="w-3 h-3"/>
                                            {{ __('dashboard/strings.search_tag_indirect') }}
                                        </span>
                                        <button type="button" x-show="canAttach(entry, rec)" x-cloak
                                                @click="attach(entry.key, rec, $event)"
                                                @blur="pendingAttach === k && cancelDetach()"
                                                @keydown.enter="$event.repeat && $event.preventDefault()"
                                                @keydown.escape="pendingAttach === k && ($event.stopPropagation(), cancelDetach())"
                                                :disabled="linkBusy"
                                                :aria-label="pendingAttach === k ? @js(__('dashboard/strings.search_link_confirm_attach')) : @js(__('dashboard/strings.search_link_btn_attach')) + ' ' + rec.identifier"
                                                :title="pendingAttach === k ? @js(__('dashboard/strings.search_link_confirm_attach')) : @js(__('dashboard/strings.search_link_btn_attach'))"
                                                :class="pendingAttach === k ? 'border-green-300 bg-green-50 text-green-700 dark:border-green-500/30 dark:bg-green-500/10 dark:text-green-300' : 'lp-divider text-slate-500 dark:text-slate-400 lp-surface-hover'"
                                                class="inline-flex items-center gap-1 rounded-md border px-2 py-1 text-[10px] font-semibold disabled:opacity-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500">
                                            <x-heroicon-o-link class="w-3 h-3"/>
                                            <span x-show="pendingAttach !== k">{{ __('dashboard/strings.search_link_btn_attach') }}</span>
                                            <span x-show="pendingAttach === k" x-cloak>{{ __('dashboard/strings.search_link_confirm_attach') }}</span>
                                        </button>
                                        <span x-show="attachNeeds(entry, rec)" x-cloak
                                              class="inline-flex items-center gap-1 text-[10px] text-slate-500 dark:text-slate-400">
                                            <x-heroicon-o-information-circle class="w-3 h-3 shrink-0"/>
                                            <span x-text="@js(__('dashboard/strings.search_link_needs')).replace(':statuses', attachNeeds(entry, rec))"></span>
                                        </span>
                                        <button type="button" x-show="canDetach(entry, rec)" x-cloak
                                                @click="detach(entry.key, rec, $event)"
                                                @blur="pendingDetach === k && cancelDetach()"
                                                @keydown.enter="$event.repeat && $event.preventDefault()"
                                                @keydown.escape="pendingDetach === k && ($event.stopPropagation(), cancelDetach())"
                                                :disabled="linkBusy"
                                                :aria-label="pendingDetach === k ? @js(__('dashboard/strings.search_link_confirm')) : @js(__('dashboard/strings.search_link_btn_detach')) + ' ' + rec.identifier"
                                                :title="pendingDetach === k ? @js(__('dashboard/strings.search_link_confirm')) : @js(__('dashboard/strings.search_link_btn_detach'))"
                                                :class="pendingDetach === k ? 'border-red-300 bg-red-50 text-red-700 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-300' : 'lp-divider text-slate-500 dark:text-slate-400 lp-surface-hover'"
                                                class="inline-flex items-center gap-1 rounded-md border px-2 py-1 text-[10px] font-semibold disabled:opacity-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500">
                                            <x-heroicon-o-link-slash class="w-3 h-3"/>
                                            <span x-show="pendingDetach !== k">{{ __('dashboard/strings.search_link_btn_detach') }}</span>
                                            <span x-show="pendingDetach === k" x-cloak>{{ __('dashboard/strings.search_link_confirm') }}</span>
                                        </button>
                                        </span>

                                        <p x-show="rec.by || rec.history" class="w-full basis-full text-[10px] text-slate-500 dark:text-slate-400">
                                            <span x-show="rec.by" x-text="rec.by && ({{ $byLine }})(rec.by)"></span>
                                            <button type="button" x-show="rec.history" x-cloak
                                                    @click="toggleHistory(rec, entry.key)"
                                                    :aria-expanded="!!historyOpen[k]"
                                                    aria-label="{{ __('dashboard/strings.search_history_show') }}"
                                                    class="inline-flex items-center gap-0.5 underline text-primary-600 dark:text-primary-300 font-semibold">
                                                {{ __('dashboard/strings.search_history') }}
                                                <x-heroicon-o-chevron-down class="w-3 h-3 transition-transform" ::class="historyOpen[k] && 'rotate-180'"/>
                                            </button>
                                        </p>

                                        <div x-show="rec.history && historyOpen[k]" x-cloak class="lp-surface w-full basis-full px-3 py-2">
                                            <span x-show="historyRows[k] === null" class="text-[10px] text-slate-400">{{ __('dashboard/strings.search_history_loading') }}</span>
                                            <span x-show="historyRows[k] === false" class="text-[10px] text-red-600 dark:text-red-400">{{ __('dashboard/strings.search_history_error') }}</span>
                                            <span x-show="Array.isArray(historyRows[k]) && !historyRows[k].length" class="text-[10px] text-slate-400">{{ __('dashboard/strings.search_history_empty') }}</span>
                                            <ul class="space-y-1.5 text-[11px]" x-show="Array.isArray(historyRows[k]) && historyRows[k].length">
                                                <template x-for="(row, ri) in (historyRows[k] || [])" :key="ri">
                                                    <li class="flex flex-wrap items-baseline gap-x-2">
                                                        <span class="text-slate-600 dark:text-slate-300" x-text="row.text"></span>
                                                        <span class="ms-auto text-slate-400" x-text="[row.who || {{ $unknownUser }}, row.at].filter(Boolean).join(' · ')"></span>
                                                    </li>
                                                </template>
                                            </ul>
                                        </div>
                                    </div>
                                </template>
                            </div>
                        </div>
                    </template>
                </div>
            </template>
        </div>
    </div>

    <div x-show="searchError && !isSearching && !auditOpen && selectedResult === null" x-cloak
         class="lp-surface p-3 mt-8 flex items-center gap-2 text-sm text-red-600 dark:text-red-400 w-full max-w-3xl">
        <x-heroicon-o-exclamation-triangle class="w-4 h-4 flex-shrink-0"/>
        <span>{{ __('dashboard/strings.search_chain_error') }}</span>
        <button type="button" @click="performSearch()"
                class="ms-auto text-xs underline text-red-600 dark:text-red-400">
            {{ __('dashboard/strings.search_chain_retry') }}
        </button>
    </div>

    <div x-show="!isSearching && !searchError && searchQuery.trim().length >= 2 && results.length === 0 && !auditOpen && selectedResult === null"
         class="text-slate-600 dark:text-slate-400 text-sm mt-8">
        {{ __('dashboard/strings.search_no_results') }} "<span x-text="searchQuery" class="text-slate-800 dark:text-white"></span>"
    </div>

    <div x-show="searchQuery.trim().length < 2 && searchQuery.trim().length > 0 && !auditOpen && selectedResult === null"
         class="text-slate-600 dark:text-slate-500 text-sm mt-8">
        {{ __('dashboard/strings.search_min_chars') }}
    </div>
</div>
