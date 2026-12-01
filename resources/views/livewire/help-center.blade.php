@section('title', __('app.help'))

<x-ui.page :title="__('app.help')">
    <div class="rt-help-app" data-help-center data-support-experience="help">
        <section class="rt-help-hero" aria-labelledby="help-hero-title" data-support-hero>
            <div class="rt-help-hero__ambient" aria-hidden="true">
                <span class="rt-help-hero__orb rt-help-hero__orb--one"></span>
                <span class="rt-help-hero__orb rt-help-hero__orb--two"></span>
                <svg viewBox="0 0 760 280" preserveAspectRatio="none">
                    <path data-support-route-path d="M-20 246C114 246 119 127 252 142C387 157 407 48 562 78C637 92 683 57 780 15" />
                    <circle data-support-route-node cx="252" cy="142" r="7" />
                    <circle data-support-route-node cx="562" cy="78" r="7" />
                </svg>
            </div>

            <div class="rt-help-hero__copy" data-support-hero-copy>
                <p class="rt-support-kicker rt-support-kicker--inverse">
                    <span class="rt-support-kicker__mark" aria-hidden="true"></span>
                    {{ __('support.help_route_label') }}
                </p>
                <h2 id="help-hero-title">{{ __('support.help_route_title') }}</h2>
                <p class="rt-help-hero__lead">{{ __('support.help_route_description') }}</p>

                <label class="rt-help-search" data-support-search>
                    <span class="sr-only">{{ __('app.search_help') }}</span>
                    <i class="far fa-search" aria-hidden="true"></i>
                    <input
                        type="search"
                        wire:model.live.debounce.300ms="query"
                        inputmode="search"
                        enterkeyhint="search"
                        autocomplete="off"
                        placeholder="{{ __('app.search_help_placeholder') }}"
                    >
                    @if ($query !== '')
                        <button type="button" wire:click="$set('query', '')" aria-label="{{ __('app.reset_search') }}">
                            <i class="far fa-times" aria-hidden="true"></i>
                        </button>
                    @endif
                </label>

                <p class="rt-help-search__status" aria-live="polite" aria-atomic="true">
                    @if ($topics->isEmpty())
                        {{ __('support.help_result_none') }}
                    @elseif ($topics->count() === 1)
                        {{ __('support.help_result_one') }}
                    @else
                        {{ __('support.help_result_many', ['count' => $topics->count()]) }}
                    @endif
                </p>
            </div>
        </section>

        <nav class="rt-help-quicknav" aria-label="{{ __('support.help_route_label') }}" data-support-quicknav>
            <a href="#help-topics">
                <span class="rt-help-quicknav__number">01</span>
                <span>
                    <strong>{{ __('support.help_quick_topics') }}</strong>
                    <small>{{ __('support.help_quick_topics_description') }}</small>
                </span>
                <i class="far fa-arrow-down" aria-hidden="true"></i>
            </a>
            <a href="#help-notifications">
                <span class="rt-help-quicknav__number">02</span>
                <span>
                    <strong>{{ __('support.help_quick_notifications') }}</strong>
                    <small>{{ __('support.help_quick_notifications_description') }}</small>
                </span>
                <i class="far fa-arrow-down" aria-hidden="true"></i>
            </a>
            <a href="#help-faq">
                <span class="rt-help-quicknav__number">03</span>
                <span>
                    <strong>{{ __('support.help_quick_faq') }}</strong>
                    <small>{{ __('support.help_quick_faq_description') }}</small>
                </span>
                <i class="far fa-arrow-down" aria-hidden="true"></i>
            </a>
        </nav>

        <div class="rt-help-workspace" id="help-topics">
            <section
                class="rt-help-topics"
                aria-labelledby="help-topics-heading"
                x-data="{
                    openTopic: null,
                    toggle(key) { this.openTopic = this.openTopic === key ? null : key },
                }"
                data-support-reveal
            >
                <header class="rt-section-heading">
                    <p class="rt-support-kicker">
                        <span class="rt-support-kicker__mark" aria-hidden="true"></span>
                        {{ __('support.help_topics_label') }}
                    </p>
                    <h2 id="help-topics-heading">{{ __('support.help_topics_title') }}</h2>
                    <p>{{ __('support.help_topics_description') }}</p>
                </header>

                <div class="rt-help-topic-groups">
                    @forelse ($topicGroups as $group => $groupTopics)
                        @php $groupKey = \Illuminate\Support\Str::slug((string) $group); @endphp
                        <section class="rt-help-topic-group" wire:key="help-group-{{ $groupKey }}">
                            <header>
                                <span>{{ str_pad((string) $loop->iteration, 2, '0', STR_PAD_LEFT) }}</span>
                                <h3>{{ $group }}</h3>
                                <small>{{ $groupTopics->count() }}</small>
                            </header>

                            <div class="rt-help-topic-group__items">
                                @foreach ($groupTopics as $topic)
                                    @php
                                        $topicKey = \Illuminate\Support\Str::slug(($topic['route'] ?? 'help').'-'.$topic['title']);
                                    @endphp
                                    <article
                                        class="rt-help-topic"
                                        data-help-topic="{{ $topicKey }}"
                                        wire:key="help-topic-{{ $topicKey }}"
                                        :data-open="openTopic === @js($topicKey) ? 'true' : 'false'"
                                    >
                                        <button
                                            type="button"
                                            x-on:click="toggle(@js($topicKey))"
                                            :aria-expanded="(openTopic === @js($topicKey)).toString()"
                                            aria-controls="help-panel-{{ $topicKey }}"
                                        >
                                            <span class="rt-help-topic__index">{{ str_pad((string) $loop->iteration, 2, '0', STR_PAD_LEFT) }}</span>
                                            <span class="rt-help-topic__copy">
                                                <strong>{{ $topic['title'] }}</strong>
                                                <small>{{ $topic['summary'] }}</small>
                                            </span>
                                            <span class="rt-help-topic__toggle" aria-hidden="true">
                                                <i class="far fa-plus"></i>
                                            </span>
                                        </button>

                                        <div
                                            id="help-panel-{{ $topicKey }}"
                                            x-show="openTopic === @js($topicKey)"
                                            x-collapse
                                            x-cloak
                                            class="rt-help-topic__panel"
                                        >
                                            <ul>
                                                @foreach ($topic['points'] as $point)
                                                    <li>
                                                        <i class="far fa-check-circle" aria-hidden="true"></i>
                                                        <span>{{ $point }}</span>
                                                    </li>
                                                @endforeach
                                            </ul>
                                            <a href="{{ $topic['href'] }}" wire:navigate>
                                                {{ __('support.help_open_area') }}
                                                <i class="far fa-arrow-right" aria-hidden="true"></i>
                                            </a>
                                        </div>
                                    </article>
                                @endforeach
                            </div>
                        </section>
                    @empty
                        <div class="rt-help-empty" data-help-empty>
                            <span><i class="far fa-search" aria-hidden="true"></i></span>
                            <h3>{{ __('app.help_no_results') }}</h3>
                            <p>{{ __('app.search_help_placeholder') }}</p>
                            <button type="button" wire:click="$set('query', '')">{{ __('app.reset_search') }}</button>
                        </div>
                    @endforelse
                </div>
            </section>

            <aside class="rt-help-personal" data-support-reveal>
                <div class="rt-help-personal__rail" aria-hidden="true"><span></span></div>
                <p>{{ __('support.help_personal_label') }}</p>
                <h2>{{ __('support.help_personal_title') }}</h2>
                <p>{{ __('support.help_personal_description') }}</p>
                <a href="{{ route('support') }}" wire:navigate>
                    <i class="far fa-headset" aria-hidden="true"></i>
                    {{ __('support.help_personal_action') }}
                </a>
                <small><i class="far fa-shield-check" aria-hidden="true"></i>{{ __('support.help_personal_tip') }}</small>
            </aside>
        </div>

        <details id="help-notifications" class="rt-help-notifications" data-support-reveal>
            <summary>
                <span class="rt-help-notifications__icon"><i class="far fa-bell" aria-hidden="true"></i></span>
                <span>
                    <strong>{{ __('support.help_notifications_title') }}</strong>
                    <small>{{ __('support.help_notifications_description') }}</small>
                </span>
                <span class="rt-help-notifications__action">
                    {{ __('support.help_notifications_open') }}
                    <i class="far fa-chevron-down" aria-hidden="true"></i>
                </span>
            </summary>
            <div class="rt-help-notifications__body">
                <livewire:settings.push-settings :show-test="true" />
            </div>
        </details>

        <section id="help-faq" class="rt-help-faq" aria-labelledby="help-faq-heading" data-support-reveal>
            <header class="rt-section-heading">
                <p class="rt-support-kicker"><span class="rt-support-kicker__mark" aria-hidden="true"></span>{{ __('support.help_faq_label') }}</p>
                <h2 id="help-faq-heading">{{ __('support.help_faq_title') }}</h2>
            </header>
            <div class="rt-help-faq__items">
                @foreach ($faqs as $faq)
                    <details>
                        <summary>
                            <span>{{ str_pad((string) $loop->iteration, 2, '0', STR_PAD_LEFT) }}</span>
                            <strong>{{ $faq['question'] }}</strong>
                            <i class="far fa-plus" aria-hidden="true"></i>
                        </summary>
                        <p>{{ $faq['answer'] }}</p>
                    </details>
                @endforeach
                <details id="map-credits" data-map-credits>
                    <summary>
                        <span aria-hidden="true"><i class="far fa-map" aria-hidden="true"></i></span>
                        <strong>{{ app()->getLocale() === 'de' ? 'Kartenansicht: Daten und Lizenzen' : 'Map preview: data and licences' }}</strong>
                        <i class="far fa-plus" aria-hidden="true"></i>
                    </summary>
                    <p>
                        {{ app()->getLocale() === 'de' ? 'Die Schichtkarte zeigt nur eine ungefähre Ortslage oder Stadtmitte, keine genaue Einsatzadresse. Ortsdaten: GeoNames und Mitwirkende, lokal gefiltert und für die Vorschau aufbereitet.' : 'The shift map shows an approximate locality or city centre, not an exact worksite address. Place data: GeoNames and contributors, filtered and adapted locally for the preview.' }}
                        <a class="underline underline-offset-2" href="https://www.geonames.org/" target="_blank" rel="noopener noreferrer">GeoNames</a>
                        (<a class="underline underline-offset-2" href="https://creativecommons.org/licenses/by/4.0/" target="_blank" rel="noopener noreferrer">CC BY 4.0</a>).
                        {{ app()->getLocale() === 'de' ? 'Deutschlandkontur: Natural Earth, vereinfacht und projiziert.' : 'Germany outline: Natural Earth, simplified and projected.' }}
                        <a class="underline underline-offset-2" href="https://www.naturalearthdata.com/about/terms-of-use/" target="_blank" rel="noopener noreferrer">Natural Earth · Public Domain</a>.
                    </p>
                </details>
            </div>
        </section>
    </div>
</x-ui.page>
