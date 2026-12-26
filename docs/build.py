#!/usr/bin/env python3
"""Builds the documentation into docs/_site:

    pip install -r docs/requirements.txt
    python3 docs/build.py

Fails when a link leads nowhere. "--api /docs" adds a link to the Swagger UI of the
server that serves the site, as examples/shop.php does.
"""
import argparse, html, json, re, shutil, sys
from pathlib import Path

import markdown
from pygments import highlight
from pygments.formatters import HtmlFormatter
from pygments.lexers import get_lexer_by_name
from pygments.util import ClassNotFound

HERE = Path(__file__).parent
SITE = HERE / '_site'
REPOSITORY = 'https://github.com/MusieTesfaye/Fastor'

NAV = [
    ('Tutorial', ['first-steps', 'php-types', 'path-parameters', 'query-parameters', 'headers-cookies', 'request-body',
                  'nested-data', 'validation', 'response-models', 'status-codes', 'errors', 'files', 'dependencies',
                  'dependency-functions', 'dependency-cleanup', 'database', 'security', 'login', 'middleware', 'cors',
                  'background-tasks', 'bigger-apps', 'testing']),
    ('Guides', ['concurrency', 'responses', 'the-request', 'websockets', 'lifecycle', 'settings', 'openapi', 'logging',
                'performance', 'deployment']),
    ('Recipes', ['recipe-pagination', 'recipe-rate-limit', 'recipe-etag', 'recipe-http-client', 'recipe-frontend',
                 'recipe-private-docs']),
    ('Reference', ['reference-app', 'reference-router', 'reference-attributes', 'reference-request', 'reference-response',
                   'reference-security', 'reference-middleware', 'reference-websocket', 'reference-pool',
                   'reference-errors', 'reference-testing', 'reference-cli']),
    ('Moving to Fastor', ['from-fastapi', 'upgrading']),
]
ORDER = ['index'] + [page for _, pages in NAV for page in pages]

# In the example of the home page. The colors are the same as in every request on the site.
SOURCES = {'$id': 'path', '$notify': 'query', '$userAgent': 'header', '$item': 'body', '$inventory': 'service'}
FENCE = re.compile(r'^```(\w+)[^\n]*\n(.*?)^```$', re.M | re.S)


def code(language, text):
    options = {'startinline': True} if language == 'php' else {}
    try:
        lexer = get_lexer_by_name(language, **options)
    except ClassNotFound:
        lexer = get_lexer_by_name('text')
    return highlight(text, lexer, HtmlFormatter(nowrap=True)).rstrip('\n')


def block(language, text):
    return f'<div class="code"><pre tabindex="0"><code>{code(language, text)}</code></pre></div>'


def exchange(text):
    """A request and its answer. Each part of the request has the color of its source."""
    request, answer = re.split(r'\n\n(?=\d{3}\n)', text, maxsplit=1)
    head, _, body = request.partition('\n\n')
    first, *headers = head.strip().split('\n')
    method, uri = first.split(' ', 1)
    path, _, query = uri.partition('?')
    e = html.escape
    lines = [f'<b>{method}</b> <span class="src-path">{e(path)}</span>'
             + (f'?<span class="src-query">{e(query)}</span>' if query else '')]
    lines += [f'<span class="src-header">{e(header)}</span>' for header in headers]
    if body.strip():
        lines += ['', f'<span class="src-body">{e(body.strip())}</span>']
    status, _, content = answer.partition('\n')
    content = content.strip()
    is_json = content[:1] in ('{', '[', '"') or content in ('true', 'false', 'null') or content.replace('.', '').isdigit()
    result = code('json' if is_json else 'text', content) if content else ''
    kind = 'ok' if status < '400' else 'bad'
    return (f'<div class="exchange"><pre tabindex="0" aria-label="Request"><code>{chr(10).join(lines)}</code></pre>'
            f'<pre tabindex="0" aria-label="Response"><code><b class="{kind}">{status}</b>' + (f'\n{result}' if result else '') + '</code></pre></div>')


def render(name):
    text = (HERE / 'pages' / f'{name}.md').read_text()
    fences = []

    def stash(match):
        fences.append((match[1], match[2]))
        return f'\nFENCE{len(fences) - 1:04}X\n'

    text = FENCE.sub(stash, text)
    md = markdown.Markdown(extensions=['tables', 'admonition', 'attr_list', 'sane_lists', 'toc'],
                           extension_configs={'toc': {'permalink': '#', 'permalink_title': 'Link to this section'}})
    body = md.convert(text)
    hero = ''
    if name == 'index':
        hero = home(fences)
        body = re.sub(r'<p>FENCE000[012]X</p>\n?', '', body)
        intro, _, body = body.partition('<h2')
        hero = hero.replace('INTRO', re.sub(r'<a class="headerlink".*?</a>', '', intro))
        body = '<h2' + body
    body = re.sub(r'<p>FENCE(\d{4})X</p>',
                  lambda m: exchange(fences[int(m[1])][1]) if fences[int(m[1])][0] == 'http' else block(*fences[int(m[1])]), body)
    body = body.replace('<table>', '<div class="table" tabindex="0"><table>').replace('</table>', '</table></div>')
    body = re.sub(r'href="([\w-]+)\.md(#[\w-]+)?"', lambda m: f'href="{m[1]}.html{m[2] or ""}"', body)
    title = re.search(r'^# (.+)$', text, re.M)[1]
    return {'title': title, 'body': body, 'hero': hero, 'toc': md.toc_tokens, 'text': text}


def home(fences):
    source = code('php', fences[0][1].split('\n\n', 3)[3].strip())
    for variable, kind in SOURCES.items():
        source = source.replace(f'<span class="nv">{variable}</span>', f'<span class="src-{kind}" data-src="{kind}">{variable}</span>')
    good, bad = exchange(fences[1][1]), exchange(fences[2][1])
    for kind in ('path', 'query', 'header', 'body'):
        good, bad = (part.replace(f'class="src-{kind}"', f'class="src-{kind}" data-src="{kind}"') for part in (good, bad))
    return f'''<section class="hero"><div class="intro">INTRO
<p><a class="start" href="first-steps.html">Start the tutorial</a> <a href="{REPOSITORY}">Source code</a></p></div>
<div class="demo"><div class="signature"><pre tabindex="0"><code>{source}</code></pre>
<ul class="legend">{''.join(f'<li><button type="button" class="src-{k}" data-src="{k}">{label}</button></li>' for k, label in
    [('path', 'path'), ('query', 'query string'), ('header', 'header'), ('body', 'body'), ('service', 'service')])}</ul></div>
<div class="requests"><div class="switch"><button type="button" aria-pressed="true" data-show="good">Valid request</button>
<button type="button" aria-pressed="false" data-show="bad">Invalid request</button></div>
<div data-request="good">{good}</div><div data-request="bad" hidden>{bad}</div></div></div></section>'''


def plain(markup):
    markup = re.sub(r'<a class="headerlink".*?</a>', '', markup)
    return re.sub(r'\s+', ' ', html.unescape(re.sub(r'<[^>]+>', ' ', markup))).strip()


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--api', metavar='URL')
    api = parser.parse_args().api
    pages = {name: render(name) for name in ORDER}
    unlisted = {path.stem for path in (HERE / 'pages').glob('*.md')} - set(ORDER)
    problems = [f'{name}.md is not in the navigation' for name in unlisted]
    ids = {name: set(re.findall(r'\bid="([^"]+)"', page['body'])) for name, page in pages.items()}
    for name, page in pages.items():
        for target, anchor in re.findall(r'href="([\w-]*?)(?:\.html)?(?:#([\w-]+))?"', page['body'] + page['hero']):
            target = target or name
            if target not in pages or (anchor and anchor not in ids[target]):
                problems.append(f'{name}.md links to {target}#{anchor}')
    if problems:
        sys.exit('\n'.join(problems))

    shutil.rmtree(SITE, ignore_errors=True)
    SITE.mkdir()
    for asset in ('style.css', 'site.js', 'recursive.woff2', 'recursive-license.txt'):
        shutil.copy(HERE / 'assets' / asset, SITE / asset)
    (SITE / '.nojekyll').touch()

    search = []
    for name, page in pages.items():
        parts = re.split(r'(?=<h2 id=")', page['body'])
        for part in parts:
            heading = re.match(r'<h2 id="([^"]+)">(.*?)</h2>', part, re.S)
            search.append({'page': page['title'], 'title': plain(heading[2]) if heading else '',
                           'url': f'{name}.html' + (f'#{heading[1]}' if heading else ''), 'text': plain(part)})
    (SITE / 'search.js').write_text('window.SEARCH = ' + json.dumps(search, ensure_ascii=False).replace('</', '<\\/') + '\n')

    template = (HERE / 'assets' / 'page.html').read_text()
    for position, name in enumerate(ORDER):
        page = pages[name]
        nav = ''
        for group, names in NAV:
            links = ''.join(f'<li><a href="{n}.html"{" aria-current=page" if n == name else ""}>{html.escape(pages[n]["title"].removeprefix("Recipe: ").capitalize() if group == "Recipes" else pages[n]["title"])}</a></li>' for n in names)
            # Without scripts, <details> still opens and closes.
            nav += f'<details{" open" if name in names or (name == "index" and group == "Tutorial") else ""}><summary>{group}</summary><ul>{links}</ul></details>'
        headings = [h for token in page['toc'] for h in token['children']]
        toc = ''
        if name != 'index' and len(headings) > 1:
            toc = '<nav class="toc" aria-label="On this page"><h2>On this page</h2><ul>' + ''.join(
                f'<li><a href="#{h["id"]}">{h["name"]}</a></li>' for h in headings) + '</ul></nav>'
        around = []
        if position > 1:
            around.append(f'<a rel="prev" href="{ORDER[position - 1]}.html"><span>Previous</span>{html.escape(pages[ORDER[position - 1]]["title"])}</a>')
        if 0 < position < len(ORDER) - 1:
            around.append(f'<a rel="next" href="{ORDER[position + 1]}.html"><span>Next</span>{html.escape(pages[ORDER[position + 1]]["title"])}</a>')
        values = {
            'TITLE': 'Fastor, a typed PHP framework' if name == 'index' else f'{html.escape(page["title"])} | Fastor',
            'KIND': 'home' if name == 'index' else 'page', 'NAV': nav, 'HERO': page['hero'], 'BODY': page['body'], 'TOC': toc,
            'AROUND': f'<nav class="around" aria-label="Previous and next page">{"".join(around)}</nav>' if around else '',
            'API': f'<a class="api" href="{html.escape(api)}">Try the API</a>' if api else '',
            'EDIT': f'{REPOSITORY}/edit/main/docs/pages/{name}.md', 'REPOSITORY': REPOSITORY,
        }
        # In one pass, so that nothing inside a page is replaced.
        (SITE / f'{name}.html').write_text(re.sub(r'%([A-Z]+)%', lambda m: values[m[1]], template))
    print(f'{len(ORDER)} pages in {SITE}')


main()
