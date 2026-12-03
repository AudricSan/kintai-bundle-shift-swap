@component('layouts.app', ['titre' => __('shift_swap.page_title')])
    <h1>{{ __('shift_swap.page_title') }}</h1>
    <p>{{ __('shift_swap.page_hint') }}</p>

    @if (session('statut'))
        <p role="status">{{ session('statut') }}</p>
    @endif

    @error('reponse') <p role="alert">{{ $message }}</p> @enderror

    @forelse ($echanges as $echange)
        <section class="card">
            <p>{{ __('shift_swap.proposal', ['demandeur' => $echange->demandeur, 'cible' => $echange->date_cible, 'mien' => $echange->date_demandeur]) }}</p>

            <form method="post" action="{{ route('bundle.shift-swap.echanges.accepter', $echange->demande_id) }}">
                @csrf
                <button class="button" type="submit">{{ __('shift_swap.accept') }}</button>
            </form>
            {{-- Le refus est celui du moteur de demandes : le collègue le fait sur l'écran de la demande. --}}
            <a class="button" href="{{ route('demandes.show', $echange->demande_id) }}">{{ __('shift_swap.refuse_link') }}</a>
        </section>
    @empty
        <p>{{ __('shift_swap.none') }}</p>
    @endforelse
@endcomponent
