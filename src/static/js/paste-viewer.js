/*
 * Uguu
 *
 * @copyright Copyright (c) 2022-2025 Go Johansson (nekunekus) <neku@pomf.se> <github.com/nokonoko>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

/* Syntax highlighting, language selection and copying for paste.php. */
(() => {
    const pasteCode = document.getElementById('paste-viewer-code');
    if (!pasteCode) {
        return;
    }

    const source = pasteCode.textContent || '';
    const languageSelect = document.getElementById('paste-language-select');
    const supportedLanguages = [
        'auto', 'plain', 'javascript', 'typescript', 'python', 'php', 'bash', 'json',
        'css', 'html', 'xml', 'c', 'cpp', 'csharp', 'java', 'go', 'rust', 'ruby',
        'sql', 'yaml', 'markdown', 'kotlin', 'swift'
    ];
    const keywordLists = {
        javascript: 'async await break case catch class const continue debugger default delete do else export extends finally for from function if import in instanceof let new of return static super switch this throw try typeof var void while with yield',
        typescript: 'abstract any as asserts async await boolean break case catch class const continue declare default delete do else enum export extends finally for from function if implements import in infer instanceof interface is keyof let module namespace never new number object of package private protected public readonly return set static string super switch symbol this throw try type typeof undefined unique unknown var void while with yield',
        python: 'and as assert async await break class continue def del elif else except False finally for from global if import in is lambda nonlocal not or pass raise return True try while with yield None',
        php: 'abstract and array as break callable case catch class clone const continue declare default do else elseif empty enddeclare endfor endforeach endif endswitch endwhile eval exit extends final finally fn for foreach function global goto if implements include include_once instanceof insteadof interface isset list match namespace new or print private protected public require require_once return static switch throw trait try unset use var while xor yield echo',
        bash: 'case coproc do done elif else esac fi for function if in select then time until while',
        json: 'false null true',
        css: 'important',
        c: 'auto break case char const continue default do double else enum extern float for goto if inline int long register restrict return short signed sizeof static struct switch typedef union unsigned void volatile while',
        cpp: 'alignas alignof and and_eq asm auto bitand bitor bool break case catch char class compl concept const consteval constexpr constinit const_cast continue co_await co_return co_yield decltype default delete do double dynamic_cast else enum explicit export extern false float for friend goto if inline int long mutable namespace new noexcept not not_eq nullptr operator or or_eq private protected public register reinterpret_cast requires return short signed sizeof static static_assert static_cast struct switch template this thread_local throw true try typedef typeid typename union unsigned using virtual void volatile wchar_t while',
        csharp: 'abstract as async await base bool break byte case catch char checked class const continue decimal default delegate do double else enum event explicit extern false finally fixed float for foreach goto if implicit in int interface internal is lock long namespace new null object operator out override params private protected public readonly ref return sbyte sealed short sizeof stackalloc static string struct switch this throw true try typeof uint ulong unchecked unsafe ushort using virtual void volatile while',
        java: 'abstract assert boolean break byte case catch char class const continue default do double else enum extends final finally float for goto if implements import instanceof int interface long native new package private protected public return short static strictfp super switch synchronized this throw throws transient try void volatile while',
        go: 'break case chan const continue default defer else fallthrough for func go goto if import interface map package range return select struct switch type var',
        rust: 'as async await break const continue crate dyn else enum extern false fn for if impl in let loop match mod move mut pub ref return self Self static struct super trait true type unsafe use where while',
        ruby: 'alias and begin break case class def defined do else elsif end ensure false for if in module next nil not or redo rescue retry return self super then true undef unless until when while yield',
        sql: 'all alter and as asc begin between by case cast check column commit constraint create cross current_date current_time database date default delete desc distinct drop else end except exists foreign from full grant group having in index inner insert intersect into is join key left like limit not null offset on or order outer primary references returning right rollback row select set table then to union unique update values view when where with',
        yaml: 'false no null true yes',
        kotlin: 'as break class continue do else false for fun if in interface is null object package return super this throw true try typealias typeof val var when while',
        swift: 'as associatedtype break case catch class continue default defer defer do else enum extension fallthrough false for func guard if import in init inout internal is let nil operator private protocol public repeat return self static struct subscript super switch throw throws true try typealias var where while'
    };
    const languageComments = {
        javascript: 'slash', typescript: 'slash', php: 'slash', css: 'slash',
        c: 'slash', cpp: 'slash', csharp: 'slash', java: 'slash', go: 'slash',
        rust: 'slash', kotlin: 'slash', swift: 'slash',
        python: 'hash', bash: 'hash', ruby: 'hash', yaml: 'hash',
        sql: 'sql', html: 'markup', xml: 'markup'
    };
    const languageExtensions = {
        js: 'javascript', mjs: 'javascript', cjs: 'javascript',
        ts: 'typescript', mts: 'typescript', cts: 'typescript',
        py: 'python', pyw: 'python', php: 'php',
        sh: 'bash', bash: 'bash', zsh: 'bash',
        json: 'json', css: 'css', scss: 'css', less: 'css',
        html: 'html', htm: 'html', xml: 'xml',
        c: 'c', h: 'c', cc: 'cpp', cpp: 'cpp', cxx: 'cpp', hh: 'cpp', hpp: 'cpp', hxx: 'cpp',
        cs: 'csharp', java: 'java', go: 'go', rs: 'rust', rb: 'ruby',
        sql: 'sql', yml: 'yaml', yaml: 'yaml', md: 'markdown', markdown: 'markdown',
        kt: 'kotlin', kts: 'kotlin', swift: 'swift'
    };
    const pasteLanguageKey = 'uguu-paste-language';

    const detectPasteLanguage = () => {
        const extensionLanguage = languageExtensions[pasteCode.dataset.extension || ''];
        if (extensionLanguage) {
            return extensionLanguage;
        }
        const trimmed = source.trim();
        if (/^<\?php\b/i.test(trimmed)) {
            return 'php';
        }
        if (/^#!.*\b(?:ba)?sh\b/m.test(source)) {
            return 'bash';
        }
        if (/^(?:<!doctype\b|<html\b|<[a-z][^>]*>)/i.test(trimmed)) {
            return 'html';
        }
        if (/^(?:from\s+\w+\s+import|import\s+\w+|def\s+\w+\s*\(|class\s+\w+.*:)/m.test(source)) {
            return 'python';
        }
        if (/^\s*print\s*\(/m.test(source)) {
            return 'python';
        }
        if (/^(?:\{|\[)/.test(trimmed)) {
            try {
                JSON.parse(trimmed);
                return 'json';
            } catch (error) {
                // Continue with the remaining lightweight source heuristics.
            }
        }
        if (/\b(?:using\s+System|namespace\s+\w+|public\s+static\s+void\s+Main)\b/.test(source)) {
            return 'csharp';
        }
        if (/#include\s*[<"]|std::\w+/.test(source)) {
            return 'cpp';
        }
        if (/\b(?:package\s+main|func\s+main\s*\()/.test(source)) {
            return 'go';
        }
        if (/\b(?:fn\s+main\s*\(|let\s+mut\s+|use\s+std::)/.test(source)) {
            return 'rust';
        }
        if (/\b(?:const|let|function|console\.|export\s|import\s)|=>/.test(source)) {
            return 'javascript';
        }
        if (/(?:^|\n)\s*[\w.#][\w.#\s-]*\s*\{/m.test(source)) {
            return 'css';
        }
        return 'plain';
    };

    /** Looks past horizontal whitespace without copying the rest of the source. */
    const nextNonSpace = (pos) => {
        let i = pos;
        while (i < source.length && (source[i] === ' ' || source[i] === '\t')) {
            i++;
        }
        return i < source.length ? source[i] : '';
    };

    const highlightPaste = (requestedLanguage) => {
        const language = requestedLanguage === 'auto' ? detectPasteLanguage() : requestedLanguage;
        pasteCode.dataset.language = language;

        if (language === 'plain') {
            pasteCode.textContent = source;
            return;
        }

        const keywords = new Set((keywordLists[language] || '').split(/\s+/));
        const commentType = languageComments[language];
        const comments = commentType === 'slash'
            ? /\/\*[\s\S]*?\*\/|\/\/[^\r\n]*/.source
            : commentType === 'hash'
                ? /#[^\r\n]*/.source
                : commentType === 'sql'
                    ? /--[^\r\n]*/.source
                    : commentType === 'markup'
                        ? /<!--[\s\S]*?-->/.source
                        : '';
        const markupTokens = commentType === 'markup'
            ? /<!doctype\b[^>]*>|<\/?[a-z][^<>]*>/i.source
            : '';
        const markdownTokens = language === 'markdown'
            ? /^#{1,6}\s.*$|`[^`]*`|\*\*[^*]+\*\*/m.source
            : '';
        const stringTokens = /"(?:\\.|[^"\\])*"|'(?:\\.|[^'\\])*'|`(?:\\.|[^`\\])*`/.source;
        const numberTokens = /\b(?:0[xX][\da-fA-F]+|\d+(?:\.\d+)?)\b/.source;
        const wordTokens = /\$?[A-Za-z_][\w$]*/.source;
        const parts = [comments, markupTokens, markdownTokens, stringTokens, numberTokens, wordTokens].filter(Boolean);
        const commentMatcher = comments ? new RegExp(`^(?:${comments})$`) : null;
        const tokenFlags = `${commentType === 'markup' ? 'gi' : 'g'}${language === 'markdown' ? 'm' : ''}`;
        const tokens = new RegExp(parts.join('|'), tokenFlags);
        const fragment = document.createDocumentFragment();
        let cursor = 0;
        let match;

        while ((match = tokens.exec(source)) !== null) {
            if (match.index > cursor) {
                fragment.appendChild(document.createTextNode(source.slice(cursor, match.index)));
            }
            const token = match[0];
            const after = tokens.lastIndex;
            let className = '';

            if ((commentMatcher && commentMatcher.test(token)) || token.startsWith('<!--')) {
                className = 'hljs-comment';
            } else if (commentType === 'markup' && token.startsWith('<')) {
                className = 'hljs-tag';
            } else if (language === 'markdown' && (/^#{1,6}\s/.test(token) || token.startsWith('**'))) {
                className = 'hljs-keyword';
            } else if (token.startsWith('"') || token.startsWith("'") || token.startsWith('`')) {
                className = ['json', 'yaml'].includes(language) && nextNonSpace(after) === ':'
                    ? 'hljs-attr'
                    : 'hljs-string';
            } else if (/^(?:\d|0[xX])/.test(token)) {
                className = 'hljs-number';
            } else if (token.startsWith('$')) {
                className = 'hljs-variable';
            } else if (
                keywords.has(token) ||
                (language === 'sql' && keywords.has(token.toLowerCase())) ||
                (language === 'yaml' && /^(?:true|false|null|yes|no)$/i.test(token))
            ) {
                className = language === 'json' ? 'hljs-literal' : 'hljs-keyword';
            } else if (/^(?:true|false|null|undefined|None|True|False)$/.test(token)) {
                className = 'hljs-literal';
            } else if (nextNonSpace(after) === '(') {
                className = 'hljs-function';
            }

            if (className) {
                const span = document.createElement('span');
                span.className = className;
                span.textContent = token;
                fragment.appendChild(span);
            } else {
                fragment.appendChild(document.createTextNode(token));
            }
            cursor = after;
        }
        if (cursor < source.length) {
            fragment.appendChild(document.createTextNode(source.slice(cursor)));
        }
        pasteCode.replaceChildren(fragment);
        tokens.lastIndex = 0;
    };

    let initialLanguage = 'auto';
    try {
        const savedLanguage = window.localStorage.getItem(pasteLanguageKey);
        if (supportedLanguages.includes(savedLanguage)) {
            initialLanguage = savedLanguage;
        }
    } catch (error) {
        // Language selection still works for this page when storage is disabled.
    }
    highlightPaste(initialLanguage);
    if (languageSelect) {
        languageSelect.value = initialLanguage;
        languageSelect.addEventListener('change', () => {
            const selectedLanguage = supportedLanguages.includes(languageSelect.value)
                ? languageSelect.value
                : 'auto';
            highlightPaste(selectedLanguage);
            try {
                if (selectedLanguage === 'auto') {
                    window.localStorage.removeItem(pasteLanguageKey);
                } else {
                    window.localStorage.setItem(pasteLanguageKey, selectedLanguage);
                }
            } catch (error) {
                // The selection applies for this page even when it cannot persist.
            }
            const updatedUrl = new URL(window.location.href);
            updatedUrl.searchParams.delete('lang');
            window.history.replaceState(null, '', updatedUrl.pathname + updatedUrl.search + updatedUrl.hash);
        });
    }
    const currentUrl = new URL(window.location.href);
    if (currentUrl.searchParams.has('lang')) {
        currentUrl.searchParams.delete('lang');
        window.history.replaceState(null, '', currentUrl.pathname + currentUrl.search + currentUrl.hash);
    }

    const pasteCopy = document.getElementById('paste-copy');
    if (pasteCopy) {
        let copyVersion = 0;
        let copyTimer = null;
        pasteCopy.addEventListener('click', async () => {
            const version = ++copyVersion;
            window.clearTimeout(copyTimer);
            pasteCopy.textContent = 'copying…';
            try {
                if (!navigator.clipboard || !navigator.clipboard.writeText) {
                    throw new Error('Clipboard access is unavailable');
                }
                await navigator.clipboard.writeText(source);
                if (version !== copyVersion) {
                    return;
                }
                pasteCopy.textContent = 'copied';
            } catch (error) {
                if (version !== copyVersion) {
                    return;
                }
                pasteCopy.textContent = 'copy unavailable';
            }
            copyTimer = window.setTimeout(() => {
                if (version === copyVersion) {
                    pasteCopy.textContent = 'copy';
                }
            }, 1800);
        });
    }
})();
