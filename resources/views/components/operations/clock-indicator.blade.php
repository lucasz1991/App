@props(['endedToday' => false])
<span class="rt-clock-indicator" aria-hidden="true">
    <i x-bind:class="({ idle: 'far fa-clock', running: 'fas fa-play', paused: 'fas fa-pause', completed: 'far fa-check' })[clockState(@js($endedToday))]"></i>
</span>
