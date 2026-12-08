<?php

namespace App\Livewire\Admin;

use App\Support\Ui\ComponentLibrary;
use Livewire\Component;

/**
 * Admin Dev Tools → UI Bibliothek: Ueberblick ueber alle Blade-Bausteine der App
 * mit Live-Beispielen. Die Seite liest nur und speichert nichts.
 */
class UiLibrary extends Component
{
    public function mount(): void
    {
        abort_unless(auth()->user()?->isAdmin(), 403);
    }

    public function render()
    {
        abort_unless(auth()->user()?->isAdmin(), 403);

        return view('livewire.admin.ui-library', ComponentLibrary::cached());
    }
}
