<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <title>{{ $site->title }}</title>
</head>
<body>
    <header>
        <h1>{{ $site->title }}</h1>
    </header>

    <main>
        @foreach ($pages as $page)
            <section>
                <h2>{{ $page->title }}</h2>
            </section>
        @endforeach
        @if ($catalog !== null)
            <section id="school-storefront">
                <h2>Витрина школы</h2>
                @forelse ($catalog['items'] as $product)
                    <article>{{ $product['name'] }}</article>
                @empty
                    <p>Товаров пока нет.</p>
                @endforelse
            </section>
        @elseif ($storefrontUnavailable)
            <span hidden data-school-storefront="unavailable"></span>
        @endif
    </main>

    <aside>
        <h2>Новости</h2>
        @forelse ($news as $item)
            <article>{{ $item['body'] ?? '' }}</article>
        @empty
            <p>Новостей пока нет.</p>
        @endforelse
    </aside>
</body>
</html>
