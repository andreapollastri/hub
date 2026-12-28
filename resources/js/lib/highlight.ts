import hljs from 'highlight.js/lib/core';
import bash from 'highlight.js/lib/languages/bash';
import css from 'highlight.js/lib/languages/css';
import diff from 'highlight.js/lib/languages/diff';
import dockerfile from 'highlight.js/lib/languages/dockerfile';
import ini from 'highlight.js/lib/languages/ini';
import javascript from 'highlight.js/lib/languages/javascript';
import json from 'highlight.js/lib/languages/json';
import markdown from 'highlight.js/lib/languages/markdown';
import php from 'highlight.js/lib/languages/php';
import scss from 'highlight.js/lib/languages/scss';
import sql from 'highlight.js/lib/languages/sql';
import twig from 'highlight.js/lib/languages/twig';
import typescript from 'highlight.js/lib/languages/typescript';
import xml from 'highlight.js/lib/languages/xml';
import yaml from 'highlight.js/lib/languages/yaml';

const languages = { bash, css, diff, dockerfile, ini, javascript, json, markdown, php, scss, sql, twig, typescript, xml, yaml };

for (const [name, definition] of Object.entries(languages)) {
    hljs.registerLanguage(name, definition);
}

const byExtension: Record<string, keyof typeof languages> = {
    php: 'php',
    phtml: 'php',
    js: 'javascript',
    mjs: 'javascript',
    cjs: 'javascript',
    jsx: 'javascript',
    ts: 'typescript',
    tsx: 'typescript',
    json: 'json',
    lock: 'json',
    yml: 'yaml',
    yaml: 'yaml',
    neon: 'yaml',
    md: 'markdown',
    sh: 'bash',
    bash: 'bash',
    css: 'css',
    scss: 'scss',
    html: 'xml',
    htm: 'xml',
    xml: 'xml',
    svg: 'xml',
    vue: 'xml',
    dist: 'xml',
    twig: 'twig',
    sql: 'sql',
    ini: 'ini',
    toml: 'ini',
    env: 'ini',
    conf: 'ini',
    diff: 'diff',
    patch: 'diff',
};

const byName: Record<string, keyof typeof languages> = {
    dockerfile: 'dockerfile',
    artisan: 'php',
    '.env': 'ini',
    '.env.example': 'ini',
    '.editorconfig': 'ini',
    '.gitattributes': 'ini',
    '.htaccess': 'ini',
};

/** The language to highlight a file with, or null to show it as plain text. */
export function languageFor(path: string): string | null {
    const name = path.split('/').pop()!.toLowerCase();

    if (name in byName) {
        return byName[name];
    }

    if (name.endsWith('.blade.php')) {
        return 'xml';
    }

    return byExtension[name.split('.').pop() ?? ''] ?? null;
}

const escapeHtml = (text: string) => text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');

/** Highlighted HTML for a piece of code. The input is always escaped. */
export function highlight(code: string, language: string | null): string {
    if (language && hljs.getLanguage(language)) {
        try {
            return hljs.highlight(code, { language, ignoreIllegals: true }).value;
        } catch {
            // Fall through to plain text.
        }
    }

    return escapeHtml(code);
}

/**
 * The same, one piece of HTML for each line. A comment or a string over many
 * lines is one tag for highlight.js: it is closed at the end of a line and
 * opened again on the next.
 */
export function highlightLines(code: string, language: string | null): string[] {
    const open: string[] = [];

    return highlight(code, language)
        .split('\n')
        .map((line) => {
            const start = open.join('');

            for (const tag of line.match(/<span[^>]*>|<\/span>/g) ?? []) {
                if (tag === '</span>') {
                    open.pop();
                } else {
                    open.push(tag);
                }
            }

            return start + line + '</span>'.repeat(open.length);
        });
}
