<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $restaurant }} · {{ $branch }} menu</title>
    @vite('resources/css/app.css')
</head>
<body class="bg-background font-sans text-foreground antialiased">
    <main class="mx-auto max-w-2xl px-6 py-12 sm:py-20">
        <header class="border-b border-foreground pb-7">
            <p class="text-xs font-semibold tracking-widest text-primary uppercase">Branch menu</p>
            <h1 class="mt-3 text-4xl font-semibold tracking-tight wrap-anywhere">{{ $restaurant }}</h1>
            <p class="mt-2 wrap-anywhere text-muted-foreground">{{ $branch }}</p>
        </header>
        @isset($notice)
            <p class="mt-8 text-lg font-medium">{{ $notice }}</p>
            @if (!empty($alternatives))
                <nav aria-label="Other branches" class="mt-10">
                    <h2 class="text-sm font-semibold text-muted-foreground">Other branches</h2>
                    @foreach ($alternatives as $other)
                        <a class="mt-3 flex items-center justify-between gap-4 rounded-xl border bg-card p-4 font-medium wrap-anywhere hover:bg-accent" href="{{ $other['url'] }}">
                            {{ $other['name'] }} <span aria-hidden="true">→</span>
                        </a>
                    @endforeach
                </nav>
            @endif
        @else
            @if ($empty)
                <p class="mt-8 text-lg font-medium">No products are available right now.</p>
            @endif
            @foreach ($categories as $category => $products)
                <section class="mt-8">
                    <h2 class="text-xl font-semibold wrap-anywhere">{{ $category }}</h2>
                    <ul class="mt-2 divide-y divide-border">
                        @forelse ($products as $product)
                            <li class="flex items-baseline justify-between gap-4 py-4">
                                <div class="min-w-0 wrap-anywhere">
                                    <span>{{ $product['name'] }}</span>
                                    @isset($product['description'])
                                        <p class="mt-1 whitespace-pre-line text-sm text-muted-foreground">{{ $product['description'] }}</p>
                                    @endisset
                                </div>
                                <span class="font-medium whitespace-nowrap tabular-nums">{{ $currency }} {{ $product['price'] }}</span>
                            </li>
                        @empty
                            <li class="text-muted-foreground">No products in this category.</li>
                        @endforelse
                    </ul>
                </section>
            @endforeach
        @endisset
    </main>
</body>
</html>
