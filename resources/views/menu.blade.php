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
            <h1 class="mt-3 text-4xl font-semibold tracking-tight">{{ $restaurant }}</h1>
            <p class="mt-2 text-muted-foreground">{{ $branch }}</p>
        </header>
        @forelse ($categories as $category => $products)
            <section class="mt-8">
                <h2 class="text-xl font-semibold">{{ $category }}</h2>
                <ul class="mt-2 divide-y divide-border">
                    @foreach ($products as $product)
                        <li class="flex items-baseline justify-between gap-4 py-4">
                            <div class="min-w-0 break-words">
                                <span>{{ $product['name'] }}</span>
                                @isset($product['description'])
                                    <p class="mt-1 whitespace-pre-line text-sm text-muted-foreground">{{ $product['description'] }}</p>
                                @endisset
                            </div>
                            <span class="font-medium tabular-nums">${{ $product['price'] }}</span>
                        </li>
                    @endforeach
                </ul>
            </section>
        @empty
            <p class="py-8 text-muted-foreground">No products have been published yet.</p>
        @endforelse
    </main>
</body>
</html>
