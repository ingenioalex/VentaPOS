<form method="POST" action="{{ route('seccionk.admin.eventos.prioridad', $evento) }}" class="inline">
    @csrf
    <input type="hidden" name="priorizado" value="{{ $evento->estaPriorizado() ? 0 : 1 }}">
    @foreach(request()->only(['tipo', 'mostrar_inactivos', 'page']) as $clave => $valor)
        <input type="hidden" name="{{ $clave }}" value="{{ $valor }}">
    @endforeach
    <button
        type="submit"
        class="{{ $evento->estaPriorizado() ? 'text-amber-500 hover:text-amber-700' : 'text-gray-400 hover:text-amber-500' }}"
        title="{{ $evento->estaPriorizado() ? 'Quitar prioridad' : 'Priorizar y colocar al inicio' }}"
    >
        <i class="fas fa-star"></i>
        @if(!empty($conTexto))
            <span class="ml-1 font-semibold">{{ $evento->estaPriorizado() ? 'Quitar prioridad' : 'Priorizar' }}</span>
        @endif
    </button>
</form>
