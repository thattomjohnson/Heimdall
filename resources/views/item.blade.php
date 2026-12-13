                    <section class="item-container{{ $app->droppable . ' ' . $app->getTagClass()}}" data-name="{{ $app->title }}" data-id="{{ $app->id }}">
                        <div class="item" style="background-color: {{ $app->colour }}">
                            <div class="app-icon-container">
                                <img class="app-icon" src="{{ $app->icon_url }}" />
                            </div>
                            <div class="details">
                                <div class="title{{ title_color($app->colour) }}">{{ $app->title }}</div>
                                @if($app->enabled())
                                <div data-id="{{ $app->id }}" data-dataonly="{{ $app->getconfig()->dataonly ?? '0' }}" class="livestats-container{{ title_color($app->colour) }}"></div>
                                @endif
                            </div>
                            <a rel="noopener noreferrer" onauxclick="this.blur();" onclick="this.blur();" class="link{{ title_color($app->colour) }}"{!! $app->link_target !!} href="{{ $app->link }}"><i class="fas {{ $app->link_icon }}"></i></a>
                            <?php /*
                            @if($app->enhanced() === true && (bool)$app->getConfig()->enabled === true)
                            <div class="tile-actions refresh">
                                <div class="icon">
                                    <i class="fas fa-arrow-rotate-right"></i>
                                </div>
                                Refresh Stats
                            </div>
                            @endif
                            */ ?>
                        </div>
                        @if(\App\User::currentUser()?->isOpenToVisitor())
                        {{-- heimdall-gusgato 0.9.0: status dot --}}
                        @php($st = $app->statusView())
                        <span class="item-status is-{{ $st['state'] }}" data-status-id="{{ $app->id }}" title="{{ $st['label'] }}"><span class="sr-only">{{ $st['label'] }}</span></span>
                        @endif
                        @if($app->tailscale)
                        {{-- heimdall-gusgato: Needs Tailscale badge --}}
                        <span class="item-ts" title="Needs Tailscale">TS<span class="sr-only"> (needs Tailscale)</span></span>
                        @endif
                        @if(\App\User::currentIsAdmin())
                        {{-- heimdall-gusgato 0.10.0: opens the library entry this tile came from --}}
                        <a class="item-edit" href="{{ route($app->link_type.'.edit', [ $app->id ]) }}"><i class="fas fa-pencil"></i></a>
                        @endif
                        @if((string)$app->appdescription !== '')<div class="tooltip">{{ $app->appdescription }}</div>@endif
                    </section>
