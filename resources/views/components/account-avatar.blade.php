@props(['user', 'size' => 'small'])
@php($avatarInitials = \App\Support\DisplayName::initials($user->name))
<span {{ $attributes->class(['rt03-account-avatar', 'rt03-account-avatar--'.$size]) }}>
    <span class="rt03-account-avatar__initial" aria-hidden="true">@if($avatarInitials !== ''){{ $avatarInitials }}@else<i data-lucide="user"></i>@endif</span>
    @if($user->avatar_path)
        <img class="rt03-account-avatar__image"
             src="{{ route('profile.photo', ['v' => $user->updated_at?->timestamp ?? 0]) }}"
             alt="" loading="lazy" decoding="async">
    @endif
</span>
