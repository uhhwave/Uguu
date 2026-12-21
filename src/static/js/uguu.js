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

/*jshint esversion: 6 */

document.addEventListener('DOMContentLoaded', () => {
    let uploadedFiles = [];
    let uploadToastTimer = null;
    const uploadStats = new WeakMap();
    let uploadBatch = [];
    let overallRate = {at: 0, loaded: 0, speed: 0};
    let overallHideTimer = null;
    const downloadJobs = new Map();
    let downloadBatch = [];
    let downloadBatchTimer = null;
    let downloadOverallRate = {at: 0, loaded: 0, speed: 0};
    const PASTE_MAX_BYTES = 1024 * 1024;
    const pasteEligibilityByRow = new WeakMap();

    // The form is progressively enhanced: without JS the file input and the
    // submit button stay visible, with JS the pretty drop zone takes over.
    const uploadForm = document.getElementById('upload-form');
    if (uploadForm) {
        uploadForm.classList.add('js');
        uploadForm.addEventListener('submit', (evt) => evt.preventDefault());
    }

    /**
     * Formats a byte count for humans.
     *
     * @param {number} bytes
     * @return {string}
     */
    const formatSize = (bytes) => {
        if (!bytes) {
            return '0 B';
        }
        const units = ['B', 'KiB', 'MiB', 'GiB', 'TiB'];
        const power = Math.min(Math.floor(Math.log(bytes) / Math.log(1024)), units.length - 1);
        const value = bytes / Math.pow(1024, power);
        return `${value >= 10 || power === 0 ? Math.round(value) : value.toFixed(1)} ${units[power]}`;
    };

    /**
     * Formats a duration in seconds for an upload ETA.
     *
     * @param {number} seconds
     * @return {string}
     */
    const formatDuration = (seconds) => {
        if (!isFinite(seconds) || seconds <= 0) {
            return '';
        }
        const total = Math.ceil(seconds);
        if (total < 60) {
            return `${total}s`;
        }
        const minutes = Math.floor(total / 60);
        if (minutes < 60) {
            return `${minutes}m ${total % 60}s`;
        }
        return `${Math.floor(minutes / 60)}h ${minutes % 60}m`;
    };

    /**
     * Maximum file size in bytes, from the data attribute on the input.
     *
     * @return {number} 0 when no limit is advertised
     */
    const maxFileSize = () => {
        const input = document.getElementById('upload-input');
        const megabytes = input ? parseInt(input.dataset.maxSize, 10) : 0;
        return megabytes > 0 ? megabytes * 1024 * 1024 : 0;
    };

    /**
     * QR codes, drawn locally.
     *
     * A link is the one thing people want to move from a laptop to a phone,
     * and a QR code does that without typing. There is no library and no
     * network request: the encoder below is byte mode, error correction level M
     * (about 15% redundancy), versions 1-10, which covers every URL this site
     * can produce (200+ characters).
     */
    const qrEncode = (() => {
        // ECC level M: ~15% of the codewords are redundancy, a good balance
        // between robustness and density for a link someone photographs.
        const ECC_PER_BLOCK = [-1, 10, 16, 26, 18, 24, 16, 18, 22, 22, 26];
        const NUM_BLOCKS = [-1, 1, 1, 1, 2, 2, 4, 4, 4, 5, 5];
        const MAX_VERSION = 10;

        const gfMul = (x, y) => {
            let z = 0;
            for (let i = 7; i >= 0; i--) {
                z = (z << 1) ^ ((z >>> 7) * 0x11d);
                z ^= ((y >>> i) & 1) * x;
            }
            return z & 0xff;
        };

        const rawModules = (version) => {
            let result = (16 * version + 128) * version + 64;
            if (version >= 2) {
                const count = Math.floor(version / 7) + 2;
                result -= (25 * count - 10) * count - 55;
                if (version >= 7) {
                    result -= 36;
                }
            }
            return result;
        };

        const totalCodewords = (version) => Math.floor(rawModules(version) / 8);
        const dataCodewords = (version) => totalCodewords(version) - ECC_PER_BLOCK[version] * NUM_BLOCKS[version];
        const charCountBits = (version) => (version < 10 ? 8 : 16);

        const payload = (bytes, version) => {
            const capacity = dataCodewords(version) * 8;
            const bits = [];
            const push = (value, length) => {
                for (let i = length - 1; i >= 0; i--) {
                    bits.push((value >>> i) & 1);
                }
            };

            push(0b0100, 4);
            push(bytes.length, charCountBits(version));
            for (const byte of bytes) {
                push(byte, 8);
            }
            push(0, Math.min(4, capacity - bits.length));
            while (bits.length % 8 !== 0) {
                bits.push(0);
            }

            const words = [];
            for (let i = 0; i < bits.length; i += 8) {
                let word = 0;
                for (let j = 0; j < 8; j++) {
                    word = (word << 1) | bits[i + j];
                }
                words.push(word);
            }
            for (let pad = 0xec; words.length < capacity / 8; pad ^= 0xec ^ 0x11) {
                words.push(pad);
            }
            return words;
        };

        const divisors = new Map();
        const rsDivisor = (degree) => {
            if (divisors.has(degree)) {
                return divisors.get(degree);
            }
            const result = new Uint8Array(degree);
            result[degree - 1] = 1;
            let root = 1;
            for (let i = 0; i < degree; i++) {
                for (let j = 0; j < degree; j++) {
                    result[j] = gfMul(result[j], root);
                    if (j + 1 < degree) {
                        result[j] ^= result[j + 1];
                    }
                }
                root = gfMul(root, 2);
            }
            divisors.set(degree, result);
            return result;
        };

        const rsRemainder = (data, divisor) => {
            const result = new Uint8Array(divisor.length);
            for (const byte of data) {
                const factor = byte ^ result[0];
                result.copyWithin(0, 1);
                result[result.length - 1] = 0;
                for (let i = 0; i < result.length; i++) {
                    result[i] ^= gfMul(divisor[i], factor);
                }
            }
            return result;
        };

        const codewords = (data, version) => {
            const numBlocks = NUM_BLOCKS[version];
            const eccLength = ECC_PER_BLOCK[version];
            const raw = totalCodewords(version);
            const shortLength = Math.floor(raw / numBlocks);
            const numShort = numBlocks - (raw % numBlocks);
            const divisor = rsDivisor(eccLength);
            const blocks = [];
            let offset = 0;
            for (let i = 0; i < numBlocks; i++) {
                const length = shortLength - eccLength + (i < numShort ? 0 : 1);
                const chunk = data.slice(offset, offset + length);
                offset += length;
                blocks.push({data: chunk, ecc: rsRemainder(chunk, divisor)});
            }
            const out = [];
            for (let i = 0; i <= shortLength - eccLength; i++) {
                for (const block of blocks) {
                    if (i < block.data.length) {
                        out.push(block.data[i]);
                    }
                }
            }
            for (let i = 0; i < eccLength; i++) {
                for (const block of blocks) {
                    out.push(block.ecc[i]);
                }
            }
            return out;
        };

        const alignmentPositions = (version) => {
            if (version === 1) {
                return [];
            }
            const count = Math.floor(version / 7) + 2;
            const step = Math.ceil((version * 4 + 4) / (count * 2 - 2)) * 2;
            const result = [6];
            for (let pos = version * 4 + 10; result.length < count; pos -= step) {
                result.splice(1, 0, pos);
            }
            return result;
        };

        const drawFormat = (set, size, mask) => {
            // Format info: 5 data bits (ECC level M is 00, then the mask number)
            // protected by a BCH(15,5) code and XORed with the standard mask.
            const data = mask;
            let rem = data;
            for (let i = 0; i < 10; i++) {
                rem = (rem << 1) ^ ((rem >>> 9) * 0x537);
            }
            const bits = ((data << 10) | rem) ^ 0x5412;
            const bit = (i) => ((bits >>> i) & 1) !== 0;

            for (let i = 0; i <= 5; i++) {
                set(8, i, bit(i));
            }
            set(8, 7, bit(6));
            set(8, 8, bit(7));
            set(7, 8, bit(8));
            for (let i = 9; i <= 14; i++) {
                set(14 - i, 8, bit(i));
            }
            for (let i = 0; i <= 7; i++) {
                set(size - 1 - i, 8, bit(i));
            }
            for (let i = 8; i <= 14; i++) {
                set(8, size - 15 + i, bit(i));
            }
            set(8, size - 8, true);
        };

        const base = (version) => {
            const size = version * 4 + 17;
            const modules = [];
            const reserved = [];
            for (let y = 0; y < size; y++) {
                modules.push(new Array(size).fill(0));
                reserved.push(new Array(size).fill(0));
            }
            const set = (x, y, dark) => {
                modules[y][x] = dark ? 1 : 0;
                reserved[y][x] = 1;
            };

            const finder = (cx, cy) => {
                for (let dy = -4; dy <= 4; dy++) {
                    for (let dx = -4; dx <= 4; dx++) {
                        const x = cx + dx;
                        const y = cy + dy;
                        if (x < 0 || y < 0 || x >= size || y >= size) {
                            continue;
                        }
                        const dist = Math.max(Math.abs(dx), Math.abs(dy));
                        set(x, y, dist !== 2 && dist !== 4);
                    }
                }
            };
            finder(3, 3);
            finder(size - 4, 3);
            finder(3, size - 4);

            for (let i = 8; i < size - 8; i++) {
                set(i, 6, i % 2 === 0);
                set(6, i, i % 2 === 0);
            }

            const align = alignmentPositions(version);
            const last = align.length - 1;
            for (let i = 0; i < align.length; i++) {
                for (let j = 0; j < align.length; j++) {
                    if ((i === 0 && j === 0) || (i === 0 && j === last) || (i === last && j === 0)) {
                        continue;
                    }
                    for (let dy = -2; dy <= 2; dy++) {
                        for (let dx = -2; dx <= 2; dx++) {
                            set(align[i] + dx, align[j] + dy, Math.max(Math.abs(dx), Math.abs(dy)) !== 1);
                        }
                    }
                }
            }

            if (version >= 7) {
                let rem = version;
                for (let i = 0; i < 12; i++) {
                    rem = (rem << 1) ^ ((rem >>> 11) * 0x1f25);
                }
                const bits = (version << 12) | rem;
                for (let i = 0; i < 18; i++) {
                    const bit = ((bits >>> i) & 1) !== 0;
                    const a = size - 11 + (i % 3);
                    const b = Math.floor(i / 3);
                    set(a, b, bit);
                    set(b, a, bit);
                }
            }

            // Reserve the format area so data placement skips it; the real bits
            // are written once the mask is known.
            drawFormat(set, size, 0);

            return {size: size, modules: modules, reserved: reserved, set: set};
        };

        const place = (modules, reserved, words) => {
            const size = modules.length;
            let index = 0;
            for (let right = size - 1; right >= 1; right -= 2) {
                if (right === 6) {
                    right = 5;
                }
                for (let vert = 0; vert < size; vert++) {
                    for (let j = 0; j < 2; j++) {
                        const x = right - j;
                        const upward = ((right + 1) & 2) === 0;
                        const y = upward ? size - 1 - vert : vert;
                        if (!reserved[y][x] && index < words.length * 8) {
                            modules[y][x] = (words[index >>> 3] >>> (7 - (index & 7))) & 1;
                            index++;
                        }
                    }
                }
            }
        };

        const maskBit = (mask, x, y) => {
            switch (mask) {
                case 0:
                    return (x + y) % 2 === 0;
                case 1:
                    return y % 2 === 0;
                case 2:
                    return x % 3 === 0;
                case 3:
                    return (x + y) % 3 === 0;
                case 4:
                    return (Math.floor(x / 3) + Math.floor(y / 2)) % 2 === 0;
                case 5:
                    return ((x * y) % 2) + ((x * y) % 3) === 0;
                case 6:
                    return (((x * y) % 2) + ((x * y) % 3)) % 2 === 0;
                default:
                    return (((x + y) % 2) + ((x * y) % 3)) % 2 === 0;
            }
        };

        const applyMask = (modules, reserved, mask) => {
            const size = modules.length;
            for (let y = 0; y < size; y++) {
                for (let x = 0; x < size; x++) {
                    if (!reserved[y][x] && maskBit(mask, x, y)) {
                        modules[y][x] ^= 1;
                    }
                }
            }
        };

        const penalty = (modules) => {
            const size = modules.length;
            const at = (x, y) => modules[y][x];
            let score = 0;

            const runScore = (get) => {
                let run = 1;
                for (let i = 1; i <= size; i++) {
                    if (i < size && get(i) === get(i - 1)) {
                        run++;
                    } else {
                        if (run >= 5) {
                            score += 3 + run - 5;
                        }
                        run = 1;
                    }
                }
            };
            for (let y = 0; y < size; y++) {
                runScore((i) => at(i, y));
            }
            for (let x = 0; x < size; x++) {
                runScore((i) => at(x, i));
            }

            for (let y = 0; y < size - 1; y++) {
                for (let x = 0; x < size - 1; x++) {
                    const c = at(x, y);
                    if (c === at(x + 1, y) && c === at(x, y + 1) && c === at(x + 1, y + 1)) {
                        score += 3;
                    }
                }
            }

            const patterns = [
                [1, 0, 1, 1, 1, 0, 1, 0, 0, 0, 0],
                [0, 0, 0, 0, 1, 0, 1, 1, 1, 0, 1]
            ];
            for (let y = 0; y < size; y++) {
                for (let x = 0; x + 11 <= size; x++) {
                    for (const pattern of patterns) {
                        let ok = true;
                        for (let i = 0; i < 11 && ok; i++) {
                            ok = at(x + i, y) === pattern[i];
                        }
                        if (ok) {
                            score += 40;
                        }
                    }
                }
            }
            for (let x = 0; x < size; x++) {
                for (let y = 0; y + 11 <= size; y++) {
                    for (const pattern of patterns) {
                        let ok = true;
                        for (let i = 0; i < 11 && ok; i++) {
                            ok = at(x, y + i) === pattern[i];
                        }
                        if (ok) {
                            score += 40;
                        }
                    }
                }
            }

            let dark = 0;
            for (let y = 0; y < size; y++) {
                for (let x = 0; x < size; x++) {
                    dark += modules[y][x];
                }
            }
            const total = size * size;
            score += Math.floor(Math.abs(dark * 20 - total * 10) / total) * 10;
            return score;
        };

        const encode = (text) => {
            const bytes = Array.from(new TextEncoder().encode(text));
            let version = 1;
            while (
                version <= MAX_VERSION &&
                4 + charCountBits(version) + bytes.length * 8 > dataCodewords(version) * 8
            ) {
                version++;
            }
            if (version > MAX_VERSION) {
                throw new Error('QR payload too long');
            }

            const words = codewords(payload(bytes, version), version);
            let best = null;
            let bestScore = Infinity;
            let bestMask = 0;
            for (let mask = 0; mask < 8; mask++) {
                const canvas = base(version);
                place(canvas.modules, canvas.reserved, words);
                applyMask(canvas.modules, canvas.reserved, mask);
                drawFormat(canvas.set, canvas.size, mask);
                const score = penalty(canvas.modules);
                if (score < bestScore) {
                    bestScore = score;
                    best = canvas;
                    bestMask = mask;
                }
            }
            return {modules: best.modules, version: version, mask: bestMask, size: best.size};
        };

        return {encode: encode};
    })();
    /**
     * Renders a URL as an inline SVG QR code.
     *
     * Throws when the text does not fit, so callers can fall back to a hint.
     *
     * @param {string} text
     * @return {SVGSVGElement}
     */
    const qrSvg = (text) => {
        const result = qrEncode.encode(text);
        const size = result.size;
        const quiet = 4;
        const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
        svg.setAttribute('viewBox', `${-quiet} ${-quiet} ${size + quiet * 2} ${size + quiet * 2}`);
        svg.setAttribute('role', 'img');
        svg.setAttribute('aria-label', 'QR code for the link');
        svg.setAttribute('shape-rendering', 'crispEdges');
        let path = '';
        for (let y = 0; y < size; y++) {
            for (let x = 0; x < size; x++) {
                if (result.modules[y][x]) {
                    path += `M${x} ${y}h1v1h-1z`;
                }
            }
        }
        const shape = document.createElementNS('http://www.w3.org/2000/svg', 'path');
        shape.setAttribute('d', path);
        shape.setAttribute('fill', 'var(--qr-foreground)');
        svg.appendChild(shape);
        return svg;
    };

    const pasteCode = document.getElementById('paste-viewer-code');
    if (pasteCode) {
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
        const highlightPaste = (requestedLanguage) => {
            const language = requestedLanguage === 'auto' ? detectPasteLanguage() : requestedLanguage;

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
                let className = '';
                if ((commentMatcher && commentMatcher.test(token)) || token.startsWith('<!--')) {
                    className = 'hljs-comment';
                } else if (commentType === 'markup' && token.startsWith('<')) {
                    className = 'hljs-tag';
                } else if (language === 'markdown' && (/^#{1,6}\s/.test(token) || token.startsWith('**'))) {
                    className = 'hljs-keyword';
                } else if (/^["'`]/.test(token)) {
                    const following = source.slice(tokens.lastIndex).match(/^\s*(.)/);
                    className = ['json', 'yaml'].includes(language) && following && following[1] === ':'
                        ? 'hljs-attr'
                        : 'hljs-string';
                } else if (/^(?:\d|0[xX])/.test(token)) {
                    className = 'hljs-number';
                } else if (/^\$/.test(token)) {
                    className = 'hljs-variable';
                } else if (
                    keywords.has(token) ||
                    (language === 'sql' && keywords.has(token.toLowerCase())) ||
                    (language === 'yaml' && /^(?:true|false|null|yes|no)$/i.test(token))
                ) {
                    className = language === 'json' ? 'hljs-literal' : 'hljs-keyword';
                } else if (/^(?:true|false|null|undefined|None|True|False)$/.test(token)) {
                    className = 'hljs-literal';
                } else if (/^\s*\(/.test(source.slice(tokens.lastIndex))) {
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
                cursor = tokens.lastIndex;
            }
            if (cursor < source.length) {
                fragment.appendChild(document.createTextNode(source.slice(cursor)));
            }
            pasteCode.replaceChildren(fragment);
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
                pasteCode.dataset.language = selectedLanguage;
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
            pasteCopy.addEventListener('click', async () => {
                try {
                    if (!navigator.clipboard || !navigator.clipboard.writeText) {
                        throw new Error('Clipboard access is unavailable');
                    }
                    await navigator.clipboard.writeText(source);
                    pasteCopy.textContent = 'copied';
                } catch (error) {
                    pasteCopy.textContent = 'copy unavailable';
                }
            });
        }

        return;
    }

    /**
     * How long a fresh upload lives, in seconds, from the page's own config.
     *
     * @return {number} 0 when the page does not advertise it
     */
    const expireSeconds = () => {
        const input = document.getElementById('upload-input');
        if (!input) {
            return 0;
        }
        const amount = parseFloat(input.dataset.expireTime || '0');
        const unit = (input.dataset.expireUnit || 'DAYS').toUpperCase();
        const factors = {
            MINUTES: 60,
            HOURS: 3600,
            DAYS: 86400,
            WEEKS: 604800,
            MONTHS: 2592000,
            YEARS: 31536000
        };
        const factor = factors[unit] || factors.DAYS;
        return amount > 0 ? Math.round(amount * factor) : 0;
    };

    /**
     * @return {number} epoch milliseconds when a fresh upload will disappear
     */
    const expiresAt = () => {
        const seconds = expireSeconds();
        return seconds ? Date.now() + seconds * 1000 : 0;
    };

    /**
     * @param {number} at epoch milliseconds
     * @return {string} something like "expires in 14 days"
     */
    const describeExpiry = (at) => {
        const ms = at - Date.now();
        if (ms <= 0) {
            return 'expired';
        }
        const minutes = Math.round(ms / 60000);
        if (minutes < 60) {
            return `expires in ${minutes} min`;
        }
        const hours = Math.round(minutes / 60);
        if (hours < 36) {
            return `expires in ${hours} h`;
        }
        const days = Math.round(hours / 24);
        return days === 1 ? 'expires in 1 day' : `expires in ${days} days`;
    };

    /**
     * Shows a QR code under a row and toggles it on later clicks.
     *
     * @param {HTMLElement} container where the button goes
     * @param {HTMLElement} row       where the panel goes
     * @param {string} url
     */
    const addQrButton = (container, row, url) => {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'qr-toggle';
        button.textContent = 'QR';
        button.title = 'show a QR code for this link';
        button.setAttribute('aria-expanded', 'false');

        button.addEventListener('click', () => {
            let panel = row.querySelector('.qr-panel');
            if (!panel) {
                panel = document.createElement('div');
                panel.className = 'qr-panel';
                panel.hidden = true;
                try {
                    panel.appendChild(qrSvg(url));
                } catch (e) {
                    const hint = document.createElement('span');
                    hint.className = 'qr-hint';
                    hint.textContent = 'this link is too long to fit in a QR code (how that happen??)';
                    panel.appendChild(hint);
                }
                row.appendChild(panel);
            }
            const open = panel.hidden;
            panel.hidden = !open;
            button.setAttribute('aria-expanded', String(open));
            button.classList.toggle('active', open);
        });

        container.appendChild(button);
    };

    /**
     * Adds "already stored" and "expires in ..." details below a finished row.
     *
     * @param {HTMLElement} row
     * @param {Object} info one entry from the server's files array
     * @return {HTMLElement} the meta line, so callers can add more to it
     */
    const addResultMeta = (row, info) => {
        const meta = document.createElement('span');
        meta.className = 'file-meta';

        const at = expiresAt();
        if (at) {
            const expiry = document.createElement('span');
            expiry.className = 'file-expiry';
            expiry.textContent = describeExpiry(at);
            expiry.title = `deleted around ${new Date(at).toLocaleString()}`;
            meta.appendChild(expiry);
        }

        row.appendChild(meta);
        return meta;
    };

    /**
     * Deletes a file with the token the server issued for it.
     *
     * The token is a secret the uploader keeps; the server stores only its
     * hash, so the link cannot be guessed or reused for another file.
     *
     * @param {string} token
     * @param {Function} onDone called when the file is gone
     */
    const deleteUpload = (token, onDone) => {
        if (!token) {
            return;
        }
        if (!window.confirm('delete this file? it disappears right away and CANNOT be restored.')) {
            return;
        }
        const body = new URLSearchParams();
        body.append('token', token);
        fetch('delete.php', {method: 'POST', body: body})
            .then((res) => res.json())
            .then((answer) => {
                if (answer && answer.success) {
                    onDone();
                }
            })
            .catch(() => {
                // The file stays where it is until it expires.
            });
    };

    const showUploadToast = (message) => {
        const toast = document.getElementById('upload-toast');
        if (!toast) {
            return;
        }
        toast.textContent = message;
        toast.hidden = false;
        window.clearTimeout(uploadToastTimer);
        uploadToastTimer = window.setTimeout(() => {
            toast.hidden = true;
        }, 2200);
    };

    /**
     * Removes an upload from the browser-local list.
     *
     * @param {string} url
     */
    const forgetUpload = (url) => {
        saveRecent(readRecent().filter((entry) => entry && entry.u !== url));
        renderRecent();
    };

    /* Recent uploads: a convenience list that lives only in this browser. */
    const RECENT_KEY = 'uguu-recent';
    const RECENT_MAX = 8;
    const RECENT_CHECK_COOLDOWN = 10000;
    let recentCheckInFlight = false;
    let lastRecentCheck = 0;

    const readRecent = () => {
        try {
            const parsed = JSON.parse(window.localStorage.getItem(RECENT_KEY) || '[]');
            return Array.isArray(parsed) ? parsed : [];
        } catch (e) {
            return [];
        }
    };

    const saveRecent = (entries) => {
        try {
            window.localStorage.setItem(RECENT_KEY, JSON.stringify(entries.slice(0, RECENT_MAX)));
        } catch (e) {
            // Private mode or a full quota: the list is only a convenience.
        }
    };

    const createPastePageUrl = (fileUrl) => {
        try {
            const uploadedUrl = new URL(fileUrl, window.location.href);
            if (
                !['http:', 'https:'].includes(uploadedUrl.protocol) ||
                !uploadedUrl.pathname.startsWith('/files/')
            ) {
                return null;
            }
            const filename = uploadedUrl.pathname.split('/').pop();
            if (!filename) {
                return null;
            }
            const pasteUrl = new URL('/paste.php', window.location.href);
            pasteUrl.searchParams.set('f', filename);
            return pasteUrl.href;
        } catch (error) {
            return null;
        }
    };

    const isLegacyPasteCandidate = (entry) => (
        entry.p !== false &&
        Number(entry.s) <= PASTE_MAX_BYTES &&
        /\.(?:txt|text|md|markdown|log|json|ya?ml|xml|html?|css|jsx?|tsx?|py|php|sh|bash|toml|ini|csv|sql|c|h|cc|cpp|cxx|hpp|cs|java|go|rs|rb|kt|swift)$/i
            .test(entry.n || entry.u)
    );

    const isPasteReadable = async (file) => {
        if (!file || file.size > PASTE_MAX_BYTES) {
            return false;
        }
        try {
            const bytes = new Uint8Array(await file.arrayBuffer());
            for (const byte of bytes) {
                if (
                    byte === 0 || (byte >= 1 && byte <= 8) || byte === 11 || byte === 12 ||
                    (byte >= 14 && byte <= 31) || byte === 127
                ) {
                    return false;
                }
            }
            new TextDecoder('utf-8', {fatal: true}).decode(bytes);
            return true;
        } catch (error) {
            return false;
        }
    };

    const checkRecentUploads = async () => {
        const now = Date.now();
        if (recentCheckInFlight || now - lastRecentCheck < RECENT_CHECK_COOLDOWN) {
            return;
        }
        const candidates = readRecent().filter(
            (entry) => entry && typeof entry.x === 'string' && /^[a-f0-9]{64}$/.test(entry.x)
        );
        if (!candidates.length) {
            renderRecent();
            return;
        }

        lastRecentCheck = now;
        recentCheckInFlight = true;
        try {
            const body = new URLSearchParams();
            body.append('action', 'check_recent');
            candidates.forEach((entry) => body.append('tokens[]', entry.x));
            const response = await fetch('delete.php', {method: 'POST', body});
            const result = await response.json();
            if (!response.ok || !result || result.success !== true || !Array.isArray(result.active)) {
                throw new Error('The server could not check recent uploads.');
            }

            const activeIndexes = new Set(
                result.active.filter((index) => Number.isInteger(index) && index >= 0 && index < candidates.length)
            );
            const tokenStatus = new Map(candidates.map((entry, index) => [entry.x, activeIndexes.has(index)]));
            const currentEntries = readRecent();
            const remainingEntries = currentEntries.filter(
                (entry) => !entry || typeof entry.x !== 'string' || tokenStatus.get(entry.x) !== false
            );
            if (remainingEntries.length !== currentEntries.length) {
                saveRecent(remainingEntries);
            }
        } catch (error) {
            showUploadToast('could not check recent uploads; keeping the list');
        } finally {
            recentCheckInFlight = false;
            renderRecent();
        }
    };

    /**
     * Rebuilds the "recent uploads" panel from localStorage.
     */
    const renderRecent = () => {
        const section = document.getElementById('recent-uploads');
        const list = document.getElementById('recent-list');
        if (!section || !list) {
            return;
        }

        const now = Date.now();
        const entries = readRecent().filter(
            (entry) => entry && typeof entry.u === 'string' && (!entry.e || entry.e > now)
        );
        saveRecent(entries);

        list.textContent = '';
        const recentCount = document.getElementById('recent-count');
        if (recentCount) {
            recentCount.textContent = String(entries.length);
            recentCount.hidden = entries.length === 0;
        }
        if (!entries.length) {
            section.hidden = true;
            return;
        }

        const recentToggle = document.getElementById('recent-toggle');
        if (recentToggle) {
            const label = list.hidden ? 'show recent uploads' : 'hide recent uploads';
            recentToggle.setAttribute('aria-label', label);
            recentToggle.title = label;
        }

        for (const entry of entries) {
            const item = document.createElement('li');
            const recentName = entry.n || entry.u.replace(/.*?:\/\//g, '');
            item.dataset.downloadSize = String(entry.s || 0);

            const link = document.createElement('a');
            link.className = 'recent-name';
            link.href = entry.u;
            link.target = '_BLANK';
            link.rel = 'noopener';
            link.textContent = recentName;
            link.title = entry.u;
            bindDownloadLink(link, item, recentName);
            item.appendChild(link);

            const meta = document.createElement('span');
            meta.className = 'recent-meta';
            const parts = [];
            if (entry.s) {
                parts.push(formatSize(entry.s));
            }
            if (entry.e) {
                parts.push(describeExpiry(entry.e));
            }
            meta.textContent = parts.join(' · ');
            item.appendChild(meta);

            const actions = document.createElement('span');
            actions.className = 'recent-actions';

            const copy = document.createElement('button');
            copy.type = 'button';
            copy.className = 'upload-clipboard-btn';
            copy.textContent = 'copy';
            copy.addEventListener('click', () => {
                copyText(entry.u, copy);
            });
            actions.appendChild(copy);
            if (entry.p === true || isLegacyPasteCandidate(entry)) {
                const pasteUrl = createPastePageUrl(entry.u);
                if (pasteUrl) {
                    const viewPaste = document.createElement('a');
                    viewPaste.className = 'paste-page-link';
                    viewPaste.href = pasteUrl;
                    viewPaste.textContent = 'view paste page';
                    actions.appendChild(viewPaste);
                }
            }
            addQrButton(actions, item, entry.u);
            if (entry.x) {
                const del = document.createElement('button');
                del.type = 'button';
                del.className = 'qr-toggle danger';
                del.textContent = 'delete';
                del.title = 'delete this file now';
                del.addEventListener('click', () => {
                    deleteUpload(entry.x, () => {
                        forgetResultUpload(entry.u);
                        forgetUpload(entry.u);
                        showUploadToast('file deleted');
                    });
                });
                actions.appendChild(del);
            }
            item.appendChild(actions);

            list.appendChild(item);
        }

        section.hidden = false;
    };

    /**
     * Records a finished upload in the browser-local list.
     *
     * @param {string} url
     * @param {Object} info server response entry
     * @param {string} name original file name
     */
    const rememberUpload = (url, info, name) => {
        const entries = readRecent().filter((entry) => entry && entry.u !== url);
        entries.unshift({
            u: url,
            n: name || '',
            s: info.size || 0,
            e: expiresAt(),
            p: false,
            x: (info.delete && info.delete.token) ? info.delete.token : ''
        });
        saveRecent(entries);
        renderRecent();
    };

    const markRecentPasteEligible = (url) => {
        const entries = readRecent();
        const entry = entries.find((item) => item && item.u === url);
        if (!entry || entry.p === true) {
            return;
        }
        entry.p = true;
        saveRecent(entries);
        renderRecent();
    };

    /**
     * Replaces the drop zone label without destroying its icon and hint.
     *
     * @param {HTMLElement} button
     * @param {string} text
     */
    const setDropText = (button, text) => {
        const title = button.querySelector('.dropzone-title');
        if (title) {
            title.textContent = text;
        } else {
            button.textContent = text;
        }
    };

    /**
     * Replaces the progress indicator of a row with an error message.
     *
     * @param {HTMLLIElement} row
     * @param {string} message
     */
    const showRowError = (row, message) => {
        const bar = row.querySelector('.file-progress');
        const percent = row.querySelector('.progress-percent');
        if (bar) {
            bar.remove();
        }
        if (percent) {
            percent.remove();
        }
        const error = document.createElement('span');
        error.className = 'file-url error';
        error.textContent = message;
        row.appendChild(error);
        row.classList.add('error');
        row.dataset.uploadFailed = '1';
        row.dataset.uploadState = 'failed';
        const detail = row.querySelector('.file-progress-detail');
        if (detail) {
            detail.remove();
        }
        updateOverall();
    };

    /**
     * Updates the single summary bar above the file list.
     */
    const updateOverall = () => {
        const panel = document.getElementById('upload-overall');
        const bar = document.getElementById('upload-overall-bar');
        const text = document.getElementById('upload-overall-text');
        if (!panel || !bar || !text) {
            return;
        }
        const rows = uploadBatch.filter((row) => row.isConnected);
        let total = 0;
        let loaded = 0;
        let active = 0;
        let failed = 0;
        rows.forEach((row) => {
            if (row.dataset.uploadState === 'failed') {
                failed += 1;
                return;
            }
            const size = Math.max(0, Number(row.dataset.uploadSize || 0));
            const done = Math.min(size, Math.max(0, Number(row.dataset.uploadLoaded || 0)));
            total += size;
            loaded += done;
            if (done < size) {
                active += 1;
            }
        });
        if (total <= 0) {
            panel.hidden = true;
            overallRate = {at: 0, loaded: 0, speed: 0};
            return;
        }
        const now = performance.now();
        if (active === 0) {
            overallRate = {at: 0, loaded: 0, speed: 0};
        } else if (!overallRate.at) {
            overallRate = {at: now, loaded, speed: 0};
        } else if (now - overallRate.at >= 250) {
            const seconds = (now - overallRate.at) / 1000;
            const delta = loaded - overallRate.loaded;
            if (delta >= 0 && seconds > 0) {
                const instant = delta / seconds;
                overallRate.speed = overallRate.speed > 0
                    ? overallRate.speed * 0.65 + instant * 0.35
                    : instant;
            }
            overallRate.at = now;
            overallRate.loaded = loaded;
        }
        const percent = Math.min(100, Math.floor((loaded / total) * 100));
        panel.hidden = false;
        bar.setAttribute('value', percent);
        let message = `${percent}% · ${formatSize(loaded)} / ${formatSize(total)}`;
        if (active > 0) {
            message += ` · ${active} uploading`;
            if (overallRate.speed > 0) {
                message += ` · ${formatSize(overallRate.speed)}/s`;
                const eta = (total - loaded) / overallRate.speed;
                if (eta > 0.5) {
                    message += ` · ${formatDuration(eta)} left`;
                }
            }
        }
        if (failed > 0) {
            message += ` · ${failed} failed`;
        }
        if (active === 0) {
            message += failed > 0 ? ' · finished with errors' : ' · done';
        }
        text.textContent = message;
        window.clearTimeout(overallHideTimer);
        if (active === 0) {
            overallHideTimer = window.setTimeout(() => {
                panel.hidden = true;
            }, 2500);
        }
    };

    /**
     * Updates one row's progress bar, percentage, speed and ETA.
     *
     * @param {HTMLElement} row
     * @param {number} loaded bytes uploaded so far across all chunks
     * @param {number} size total file size
     */
    const updateRowProgress = (row, loaded, size) => {
        const bar = row.querySelector('.file-progress');
        const percentIndicator = row.querySelector('.progress-percent');
        const detail = row.querySelector('.file-progress-detail');
        const safeSize = Math.max(1, size);
        const clamped = Math.max(0, Math.min(loaded, safeSize));
        const progressPercent = Math.min(100, Math.floor((clamped / safeSize) * 100));
        if (bar) {
            bar.setAttribute('value', progressPercent);
        }
        if (percentIndicator) {
            percentIndicator.textContent = `${progressPercent}%`;
        }
        row.dataset.uploadLoaded = String(clamped);
        const now = performance.now();
        let stat = uploadStats.get(row);
        if (!stat) {
            stat = {at: now, loaded: clamped, speed: 0};
            uploadStats.set(row, stat);
        } else if (now - stat.at >= 250) {
            const seconds = (now - stat.at) / 1000;
            const delta = clamped - stat.loaded;
            if (delta >= 0 && seconds > 0) {
                const instant = delta / seconds;
                stat.speed = stat.speed > 0
                    ? stat.speed * 0.65 + instant * 0.35
                    : instant;
            }
            stat.at = now;
            stat.loaded = clamped;
        }
        if (detail) {
            const parts = [`${formatSize(clamped)} / ${formatSize(safeSize)}`];
            if (stat.speed > 0) {
                parts.push(`${formatSize(stat.speed)}/s`);
                const eta = (safeSize - clamped) / stat.speed;
                if (eta > 0.5) {
                    parts.push(`${formatDuration(eta)} left`);
                }
            }
            detail.textContent = parts.join(' · ');
        }
        updateOverall();
    };

    /**
     * Sets up the elements inside file upload rows.
     *
     * @param {File} file
     * @return {HTMLLIElement} row
     */
    const addRow = (file) => {
        const row = document.createElement('li');
        pasteEligibilityByRow.set(row, isPasteReadable(file));
        const name = document.createElement('span');
        name.textContent = file.name;
        name.className = 'file-name';
        name.title = file.name;

        const size = document.createElement('span');
        size.className = 'file-size';
        size.textContent = formatSize(file.size);

        const progressIndicator = document.createElement('span');
        progressIndicator.className = 'progress-percent';
        progressIndicator.textContent = '0%';

        const progressBar = document.createElement('progress');
        progressBar.className = 'file-progress';
        progressBar.setAttribute('max', '100');
        progressBar.setAttribute('value', '0');

        const detail = document.createElement('span');
        detail.className = 'file-progress-detail';
        detail.textContent = `0 B / ${formatSize(file.size)}`;

        row.dataset.uploadSize = String(file.size);
        row.dataset.uploadLoaded = '0';
        row.dataset.uploadState = 'uploading';

        // Keep one aggregate bar per upload session. A new batch starts once
        // everything from the previous batch has finished, so old result rows
        // still on screen do not make the next upload start near 100%.
        if (!uploadBatch.some((candidate) => candidate.isConnected && candidate.dataset.uploadState === 'uploading')) {
            uploadBatch = [];
        }
        uploadBatch.push(row);

        row.appendChild(name);
        row.appendChild(size);
        row.appendChild(progressBar);
        row.appendChild(progressIndicator);
        row.appendChild(detail);

        document.getElementById('upload-filelist').appendChild(row);
        window.clearTimeout(overallHideTimer);
        updateOverall();
        return row;
    };

    /**
     * Copies text to the clipboard without a selection hack where possible.
     *
     * @param {string} text
     * @param {HTMLButtonElement|null} button
     */
    const copyText = (text, button) => {
        const flash = () => {
            if (!button) {
                return;
            }
            button.classList.add('copied');
            // Icon-only buttons keep their text, text buttons say "Copied!".
            if (button.textContent.trim()) {
                const original = button.textContent;
                button.textContent = 'copied!';
                setTimeout(() => {
                    button.textContent = original;
                    button.classList.remove('copied');
                }, 1500);
            } else {
                button.title = 'copied!';
                setTimeout(() => {
                    button.title = 'copy link';
                    button.classList.remove('copied');
                }, 1500);
            }
        };

        const fallback = () => {
            const textarea = document.createElement('textarea');
            textarea.value = text;
            textarea.setAttribute('readonly', '');
            textarea.style.position = 'fixed';
            textarea.style.opacity = '0';
            document.body.appendChild(textarea);
            textarea.select();
            try {
                document.execCommand('copy');
            } catch (e) {
                // Nothing else we can do here.
            }
            document.body.removeChild(textarea);
            flash();
        };

        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(text).then(flash).catch(fallback);
        } else {
            fallback();
        }
    };

    /**
     * Creates a button that copies all links from successfully uploaded files.
     */
    const updateUploadResultsHeader = () => {
        const header = document.getElementById('upload-results-head');
        const countLabel = document.getElementById('upload-results-count');
        const copyAll = document.getElementById('copy-all-btn');
        if (!header || !countLabel || !copyAll) {
            return;
        }
        const count = uploadedFiles.length;
        header.hidden = count === 0;
        countLabel.textContent = `${count} upload${count === 1 ? '' : 's'}`;
        copyAll.hidden = count <= 1;
    };

    /**
     * Removes a deleted upload from the current results and updates Copy All.
     *
     * @param {string} url
     */
    const forgetResultUpload = (url) => {
        const index = uploadedFiles.indexOf(url);
        if (index !== -1) {
            uploadedFiles.splice(index, 1);
        }
        const fileList = document.getElementById('upload-filelist');
        if (fileList) {
            Array.from(fileList.children).forEach((row) => {
                if (row.dataset.fileUrl === url) {
                    row.remove();
                }
            });
        }
        updateUploadResultsHeader();
    };


    /**
     * Complete the uploading process by checking the response status and, if the
     * upload was successful, writing the URL(s) and creating the copy element(s)
     * for the files.
     *
     * @param {ProgressEvent} evt
     */
    const handleUploadComplete = (evt) => {
        const xhr = evt.target;
        const bar = xhr.bar;
        const row = xhr.row;
        const percentIndicator = xhr.percent;
        let uploadSucceeded = false;

        percentIndicator.style.visibility = 'hidden';
        bar.style.visibility = 'hidden';
        row.removeChild(bar);
        row.removeChild(percentIndicator);
        const detail = row.querySelector('.file-progress-detail');
        if (detail) {
            detail.remove();
        }
        const respStatus = xhr.status;

        const url = document.createElement('span');
        url.className = 'file-url';
        row.appendChild(url);

        const link = document.createElement('a');
        if (respStatus === 200) {
            let response = null;
            try {
                response = JSON.parse(xhr.responseText);
            } catch (e) {
                response = null;
            }
            if (response && response.success && response.files && response.files[0]) {
                const info = response.files[0];
                const fileUrl = info.url;
                row.dataset.fileUrl = fileUrl;
                link.textContent = fileUrl.replace(/.*?:\/\//g, '');
                link.href = fileUrl;
                link.target = "_BLANK";
                url.appendChild(link);
                const nameEl = row.querySelector('.file-name');
                bindDownloadLink(link, row, nameEl ? nameEl.textContent : '');
                uploadedFiles.push(fileUrl);
                updateUploadResultsHeader();


                const copy = document.createElement('button');
                copy.className = 'upload-clipboard-btn';

                const glyph = document.createElement('img');
                copy.appendChild(glyph);

                url.appendChild(copy);

                copy.setAttribute('aria-label', 'Copy link');
                copy.title = 'Copy link';
                copy.addEventListener("click", () => {
                    copyText(fileUrl, copy);
                });

                const meta = addResultMeta(row, info);
                addQrButton(meta, row, fileUrl);
                if (info.delete && info.delete.token) {
                    const del = document.createElement('button');
                    del.type = 'button';
                    del.className = 'qr-toggle danger';
                    del.textContent = 'delete';
                    del.title = 'delete this file now';
                    del.addEventListener('click', () => {
                        deleteUpload(info.delete.token, () => {
                            row.remove();
                            forgetResultUpload(fileUrl);
                            forgetUpload(fileUrl);
                            showUploadToast('file deleted');
                        });
                    });
                    meta.appendChild(del);
                }

                rememberUpload(fileUrl, info, nameEl ? nameEl.textContent : '');
                const pasteEligibility = pasteEligibilityByRow.get(row);
                if (pasteEligibility) {
                    pasteEligibility.then((eligible) => {
                        const pasteUrl = eligible && createPastePageUrl(fileUrl);
                        if (!pasteUrl || !row.isConnected) {
                            return;
                        }
                        const viewPaste = document.createElement('a');
                        viewPaste.className = 'paste-page-link';
                        viewPaste.href = pasteUrl;
                        viewPaste.textContent = 'view paste page';
                        url.appendChild(document.createTextNode(' · '));
                        url.appendChild(viewPaste);
                        markRecentPasteEligible(fileUrl);
                    });
                }
                uploadSucceeded = true;

            } else {
                link.textContent = `Error: ${response && response.description ? response.description : 'Invalid server response'}`;
                url.appendChild(link);
            }
        } else if (respStatus === 413) {
            link.textContent = 'File too big!';
            url.appendChild(link);
        } else if (respStatus === 415) {
            // The filetype blacklist rejected the file. The server answers
            // with an HTML error page here, so there is no JSON description
            // to show; say what happened in plain words.
            link.textContent = 'this file type is not allowed';
            url.appendChild(link);
        } else {
            let description = `upload failed (HTTP ${respStatus})`;
            if (respStatus === 0) {
                description = 'network error! the upload did not reach the server';
            }
            try {
                const response = JSON.parse(xhr.responseText);
                if (response && response.description) {
                    description = response.description;
                }
            } catch (e) {
                // The server did not answer with JSON (proxy error page, etc).
            }
            link.textContent = description;
            url.appendChild(link);
        }
        if (!uploadSucceeded) {
            row.dataset.uploadFailed = '1';
            row.dataset.uploadState = 'failed';
        } else {
            row.dataset.uploadState = 'done';
            if (row.dataset.uploadSize) {
                row.dataset.uploadLoaded = row.dataset.uploadSize;
            }
        }
        window.clearTimeout(overallHideTimer);
        updateOverall();
        return uploadSucceeded;
    };

    /**
     * Maximum size of a single request body, in bytes.
     *
     * Cloudflare rejects request bodies larger than 100 MB with a 413, so big
     * files are split into 90 MB chunks and stitched back together by the
     * server before they are registered. 90 MB keeps every request safely
     * under the 100 MB edge limit while cutting the number of round trips.
     */
    const CHUNK_SIZE = 90 * 1024 * 1024;

    /**
     * Creates a random id that ties all chunks of one upload together.
     *
     * @return {string} hex string
     */
    const makeChunkId = () => {
        const bytes = new Uint8Array(16);
        (window.crypto || window.msCrypto).getRandomValues(bytes);
        let id = '';
        for (let i = 0; i < bytes.length; i++) {
            id += bytes[i].toString(16).padStart(2, '0');
        }
        return id;
    };

    /**
     * Sends one chunk (or a whole small file) to the server and continues with
     * the next chunk once the server has stored it.
     *
     * @param {File} file          the original file
     * @param {HTMLLIElement} row
     * @param {Object|null} meta    chunk metadata, null for a normal upload
     * @param {number} index        index of this chunk
     * @param {number} total        total number of chunks
     */
    const sendPart = (file, row, meta, index, total, onComplete) => {
        const bar = row.querySelector('.file-progress');
        const percentIndicator = row.querySelector('.progress-percent');
        const size = file.size;
        const start = index * CHUNK_SIZE;
        const end = Math.min(size, start + CHUNK_SIZE);
        const blob = file.slice(start, end);

        const xhr = new XMLHttpRequest();
        xhr.open('POST', 'upload.php');

        xhr.row = row;
        xhr.bar = bar;
        xhr.percent = percentIndicator;
        xhr.upload.bar = bar;
        xhr.upload.percent = percentIndicator;

        xhr.upload.onprogress = (evt) => {
            if (!evt.lengthComputable) {
                return;
            }
            updateRowProgress(row, start + evt.loaded, size);
        };

        xhr.addEventListener('load', () => {
            if (xhr.status !== 200 || index + 1 >= total) {
                const success = handleUploadComplete({ target: xhr });
                if (onComplete) {
                    onComplete(success);
                }
                return;
            }
            sendPart(file, row, meta, index + 1, total, onComplete);
        }, false);
        xhr.addEventListener('error', () => {
            const success = handleUploadComplete({ target: xhr });
            if (onComplete) {
                onComplete(success);
            }
        }, false);

        const form = new FormData();
        form.append('files[]', blob, file.name);
        if (meta) {
            form.append('uguu_chunk', JSON.stringify({
                id: meta.id,
                index: index,
                total: total,
                name: file.name,
                type: file.type || 'application/octet-stream',
                size: size
            }));
        }
        xhr.send(form);
    };

    /**
     * Uploads a file, splitting it into chunks when it is too big for a
     * single request.
     *
     * @param {File} file
     * @param {HTMLLIElement} row
     */
    const uploadFile = (file, row, onComplete) => {
        const limit = maxFileSize();
        if (limit > 0 && file.size > limit) {
            showRowError(row, `too big, the limit is ${formatSize(limit)}`);
            if (onComplete) {
                onComplete(false);
            }
            return;
        }
        const total = Math.max(1, Math.ceil(file.size / CHUNK_SIZE));
        const meta = total > 1 ? { id: makeChunkId() } : null;
        sendPart(file, row, meta, 0, total, onComplete);
    };

    /**
     * Hands a finished Blob to the browser's regular download flow.
     *
     * @param {Blob} blob
     * @param {string} filename
     */
    const saveBlob = (blob, filename) => {
        const objectUrl = URL.createObjectURL(blob);
        const anchor = document.createElement('a');
        anchor.href = objectUrl;
        anchor.download = filename || 'download';
        anchor.style.display = 'none';
        document.body.appendChild(anchor);
        anchor.click();
        anchor.remove();
        window.setTimeout(() => URL.revokeObjectURL(objectUrl), 60000);
    };

    /**
     * Updates one active download row with bytes, speed and ETA.
     *
     * @param {Object} job
     */
    const updateDownloadUI = (job) => {
        const percent = job.total > 0
            ? Math.min(100, Math.floor((job.loaded / job.total) * 100))
            : null;
        if (percent === null) {
            job.bar.removeAttribute('value');
            job.percent.textContent = '…';
        } else {
            job.bar.setAttribute('value', String(percent));
            job.percent.textContent = `${percent}%`;
        }

        const now = performance.now();
        if (!job.rateAt) {
            job.rateAt = now;
            job.rateLoaded = job.loaded;
        } else if (now - job.rateAt >= 250) {
            const seconds = (now - job.rateAt) / 1000;
            const delta = job.loaded - job.rateLoaded;
            if (delta >= 0 && seconds > 0) {
                const instant = delta / seconds;
                job.speed = job.speed > 0
                    ? job.speed * 0.65 + instant * 0.35
                    : instant;
            }
            job.rateAt = now;
            job.rateLoaded = job.loaded;
        }

        const parts = [];
        if (job.total > 0) {
            parts.push(`${formatSize(job.loaded)} / ${formatSize(job.total)}`);
        } else {
            parts.push(formatSize(job.loaded));
        }
        if (job.speed > 0) {
            parts.push(`${formatSize(job.speed)}/s`);
            if (job.total > 0) {
                const eta = (job.total - job.loaded) / job.speed;
                if (eta > 0.5) {
                    parts.push(`${formatDuration(eta)} left`);
                }
            }
        }
        job.detail.textContent = parts.join(' · ');
        updateDownloadOverall();
    };

    /**
     * Updates the aggregate bar for all downloads started in this batch.
     */
    const updateDownloadOverall = () => {
        const panel = document.getElementById('download-overall');
        const bar = document.getElementById('download-overall-bar');
        const text = document.getElementById('download-overall-text');
        if (!panel || !bar || !text) {
            return;
        }

        let total = 0;
        let loaded = 0;
        let active = 0;
        let failed = 0;
        let unknownTotal = false;
        downloadBatch.forEach((job) => {
            if (job.state === 'failed') {
                failed += 1;
                return;
            }
            if (job.state === 'cancelled') {
                return;
            }
            const jobTotal = job.total > 0 ? job.total : 0;
            const jobLoaded = job.state === 'done' && jobTotal > 0
                ? jobTotal
                : Math.min(job.loaded, jobTotal > 0 ? jobTotal : job.loaded);
            if (jobTotal > 0) {
                total += jobTotal;
                loaded += jobLoaded;
            } else {
                unknownTotal = true;
                loaded += job.loaded;
            }
            if (job.state === 'active') {
                active += 1;
            }
        });

        window.clearTimeout(downloadBatchTimer);
        if (active === 0 && total <= 0 && failed === 0) {
            panel.hidden = true;
            downloadBatch = [];
            downloadOverallRate = {at: 0, loaded: 0, speed: 0};
            return;
        }

        const now = performance.now();
        if (active === 0) {
            downloadOverallRate = {at: 0, loaded: 0, speed: 0};
        } else if (!downloadOverallRate.at) {
            downloadOverallRate = {at: now, loaded, speed: 0};
        } else if (now - downloadOverallRate.at >= 250) {
            const seconds = (now - downloadOverallRate.at) / 1000;
            const delta = loaded - downloadOverallRate.loaded;
            if (delta >= 0 && seconds > 0) {
                const instant = delta / seconds;
                downloadOverallRate.speed = downloadOverallRate.speed > 0
                    ? downloadOverallRate.speed * 0.65 + instant * 0.35
                    : instant;
            }
            downloadOverallRate.at = now;
            downloadOverallRate.loaded = loaded;
        }

        panel.hidden = false;
        let message = '';
        if (active > 0 && (unknownTotal || total <= 0)) {
            bar.removeAttribute('value');
            message = `${formatSize(loaded)} downloaded · ${active} downloading`;
            if (downloadOverallRate.speed > 0) {
                message += ` · ${formatSize(downloadOverallRate.speed)}/s`;
            }
        } else if (total > 0 && !unknownTotal) {
            const percent = Math.min(100, Math.floor((loaded / total) * 100));
            bar.setAttribute('value', String(percent));
            message = `${percent}% · ${formatSize(loaded)} / ${formatSize(total)}`;
            if (active > 0) {
                message += ` · ${active} downloading`;
                if (downloadOverallRate.speed > 0) {
                    message += ` · ${formatSize(downloadOverallRate.speed)}/s`;
                    const eta = (total - loaded) / downloadOverallRate.speed;
                    if (eta > 0.5) {
                        message += ` · ${formatDuration(eta)} left`;
                    }
                }
            } else {
                message += failed > 0 ? ' · finished with errors' : ' · done';
            }
        } else {
            bar.setAttribute('value', '0');
            message = failed === 1 ? 'download failed' : `${failed} downloads failed`;
        }
        if (failed > 0 && active > 0) {
            message += ` · ${failed} failed`;
        }
        text.textContent = message;

        if (active === 0) {
            downloadBatchTimer = window.setTimeout(() => {
                downloadBatch = [];
                panel.hidden = true;
                downloadOverallRate = {at: 0, loaded: 0, speed: 0};
            }, 2500);
        }
    };

    /**
     * Finishes a download job and leaves a short status line in its row.
     *
     * @param {Object} job
     * @param {string} state done, failed or cancelled
     * @param {string} [message]
     */
    const finishDownload = (job, state, message) => {
        if (job.finished) {
            return;
        }
        job.finished = true;
        job.state = state;
        if (job.cancelButton) {
            job.cancelButton.remove();
            job.cancelButton = null;
        }
        downloadJobs.delete(job.row);

        if (state === 'done') {
            if (job.total > 0) {
                job.loaded = job.total;
                job.bar.setAttribute('value', '100');
                job.percent.textContent = '100%';
            } else {
                job.bar.removeAttribute('value');
                job.percent.textContent = '100%';
            }
            job.detail.textContent = `saved · ${formatSize(job.loaded)}`;
            job.cleanupTimer = window.setTimeout(() => job.ui.remove(), 3000);
        } else {
            job.ui.classList.add('error');
            job.bar.style.display = 'none';
            job.percent.style.display = 'none';
            job.detail.textContent = state === 'cancelled'
                ? 'download cancelled'
                : `download failed: ${message || 'network error'}`;
            job.cleanupTimer = window.setTimeout(() => job.ui.remove(), 4500);
        }
        updateDownloadOverall();
    };

    /**
     * Streams one download into the chosen file (or a Blob fallback), keeping
     * the row and aggregate progress bars up to date.
     *
     * @param {Object} job
     * @param {string} url
     * @param {string} filename
     * @param {Promise|null} pickerPromise
     */
    const runDownload = async (job, url, filename, pickerPromise) => {
        if (pickerPromise) {
            try {
                const handle = await pickerPromise;
                if (job.controller.signal.aborted) {
                    finishDownload(job, 'cancelled');
                    return;
                }
                job.writable = await handle.createWritable();
            } catch (error) {
                if (job.controller.signal.aborted || (error && error.name === 'AbortError')) {
                    finishDownload(job, 'cancelled');
                    return;
                }
                // No usable save picker (permissions, iframe, policy): fall back to a Blob download.
                job.writable = null;
            }
        }

        try {
            if (job.controller.signal.aborted) {
                throw new DOMException('Aborted', 'AbortError');
            }
            const response = await fetch(url, {
                signal: job.controller.signal,
                credentials: 'same-origin',
                cache: 'no-store'
            });
            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }

            const encoded = Boolean(response.headers.get('Content-Encoding'));
            const headerLength = encoded ? NaN : Number.parseInt(response.headers.get('Content-Length') || '', 10);
            const fallbackLength = Number(job.row.dataset.uploadSize || job.row.dataset.downloadSize || 0);
            job.total = Number.isFinite(headerLength) && headerLength > 0
                ? headerLength
                : (fallbackLength > 0 ? fallbackLength : 0);
            updateDownloadUI(job);

            let blob = null;
            if (response.body && typeof response.body.getReader === 'function') {
                const reader = response.body.getReader();
                if (job.writable) {
                    while (true) {
                        const {done, value} = await reader.read();
                        if (done) {
                            break;
                        }
                        if (value && value.byteLength) {
                            await job.writable.write(value);
                            job.loaded += value.byteLength;
                            updateDownloadUI(job);
                        }
                        if (job.controller.signal.aborted) {
                            throw new DOMException('Aborted', 'AbortError');
                        }
                    }
                    await job.writable.close();
                    job.writable = null;
                } else {
                    const chunks = [];
                    while (true) {
                        const {done, value} = await reader.read();
                        if (done) {
                            break;
                        }
                        if (value && value.byteLength) {
                            chunks.push(value);
                            job.loaded += value.byteLength;
                            updateDownloadUI(job);
                        }
                        if (job.controller.signal.aborted) {
                            throw new DOMException('Aborted', 'AbortError');
                        }
                    }
                    blob = new Blob(chunks, {
                        type: response.headers.get('Content-Type') || 'application/octet-stream'
                    });
                }
            } else {
                const whole = await response.blob();
                job.loaded = whole.size;
                if (job.writable) {
                    await job.writable.write(whole);
                    await job.writable.close();
                    job.writable = null;
                } else {
                    blob = whole;
                }
                updateDownloadUI(job);
            }

            if (job.total <= 0) {
                job.total = job.loaded;
            }
            if (blob) {
                saveBlob(blob, filename);
            }
            finishDownload(job, 'done');
        } catch (error) {
            if (job.writable) {
                try {
                    await job.writable.abort();
                } catch (abortError) {
                    // The stream is already gone.
                }
                job.writable = null;
            }
            if ((error && error.name === 'AbortError') || job.controller.signal.aborted) {
                finishDownload(job, 'cancelled');
                return;
            }
            finishDownload(job, 'failed', error && error.message ? error.message : 'network error');
        }
    };

    /**
     * Starts a download with progress feedback. The save picker (when present)
     * is opened synchronously so the browser still sees a user gesture; older
     * browsers fall back to a streamed Blob download.
     *
     * @param {string} url
     * @param {HTMLElement} row
     * @param {string} filename
     */
    const startDownload = (url, row, filename) => {
        if (downloadJobs.has(row)) {
            return;
        }
        const existing = row.querySelector('.download-progress');
        if (existing) {
            existing.remove();
        }

        const controller = new AbortController();
        const wrap = document.createElement('div');
        wrap.className = 'download-progress';
        const bar = document.createElement('progress');
        bar.className = 'file-progress';
        bar.setAttribute('max', '100');
        bar.setAttribute('value', '0');
        const percent = document.createElement('span');
        percent.className = 'progress-percent';
        percent.textContent = '0%';
        const detail = document.createElement('span');
        detail.className = 'download-detail';
        detail.textContent = 'preparing…';
        const cancelButton = document.createElement('button');
        cancelButton.type = 'button';
        cancelButton.className = 'download-cancel';
        cancelButton.textContent = 'cancel';
        wrap.appendChild(bar);
        wrap.appendChild(percent);
        wrap.appendChild(detail);
        wrap.appendChild(cancelButton);
        row.appendChild(wrap);

        const job = {
            row,
            ui: wrap,
            bar,
            percent,
            detail,
            cancelButton,
            controller,
            writable: null,
            loaded: 0,
            total: 0,
            speed: 0,
            rateAt: 0,
            rateLoaded: 0,
            state: 'active',
            finished: false,
            cleanupTimer: null
        };
        cancelButton.addEventListener('click', (event) => {
            event.preventDefault();
            event.stopPropagation();
            controller.abort();
        });

        if (!downloadBatch.some((candidate) => candidate.state === 'active')) {
            downloadBatch = [];
            downloadOverallRate = {at: 0, loaded: 0, speed: 0};
        }
        downloadBatch.push(job);
        downloadJobs.set(row, job);
        window.clearTimeout(downloadBatchTimer);
        updateDownloadOverall();

        let pickerPromise = null;
        if (typeof window.showSaveFilePicker === 'function') {
            try {
                pickerPromise = window.showSaveFilePicker({suggestedName: filename || 'download'});
            } catch (error) {
                pickerPromise = null;
            }
        }
        runDownload(job, url, filename, pickerPromise);
    };

    /**
     * Intercepts plain left clicks on same-origin download links. Modifier
     * clicks and right-click "Save link as" keep their native browser behavior.
     *
     * @param {HTMLAnchorElement} link
     * @param {HTMLElement} row
     * @param {string} filename
     */
    const bindDownloadLink = (link, row, filename) => {
        link.addEventListener('click', (event) => {
            if (
                event.defaultPrevented || event.button !== 0 ||
                event.metaKey || event.ctrlKey || event.shiftKey || event.altKey ||
                typeof window.fetch !== 'function'
            ) {
                return;
            }
            let target;
            try {
                target = new URL(link.href, window.location.href);
            } catch (error) {
                return;
            }
            if (target.origin !== window.location.origin) {
                return;
            }
            event.preventDefault();
            startDownload(target.href, row, filename || 'download');
        });
    };

    /**
     * Prevents the browser for allowing the normal actions associated with an event.
     * This is used by event handlers to allow custom functionality without
     * having to worry about the other consequences of that action.
     *
     * @param {Event} evt
     */
    const stopDefaultEvent = (evt) => {
        evt.stopPropagation();
        evt.preventDefault();
    };

    /**
     * Adds 1 to the state and changes the text.
     *
     * @param {Object} state
     * @param {HTMLButtonElement} element
     * @param {DragEvent} evt
     */
    const handleDrag = (state, element, evt) => {
        stopDefaultEvent(evt);
        if (state.dragCount === 1) {
            setDropText(element, 'drop it here~');
        }
        state.dragCount += 1;
    };

    /**
     * Subtracts 1 from the state and changes the text back.
     *
     * @param {Object} state
     * @param {HTMLButtonElement} element
     * @param {DragEvent} evt
     */
    const handleDragAway = (state, element, evt) => {
        stopDefaultEvent(evt);
        state.dragCount -= 1;
        if (state.dragCount === 0) {
            setDropText(element, 'drop or paste file(s) here');
        }
    };

    /**
     * Prepares files for uploading after being added via drag-drop.
     *
     * @param {Object} state
     * @param {HTMLButtonElement} element
     * @param {DragEvent} evt
     */
    const handleDragDrop = (state, element, evt) => {
        stopDefaultEvent(evt);
        handleDragAway(state, element, evt);
        const len = evt.dataTransfer.files.length;
        for (let i = 0; i < len; i++) {
            const file = evt.dataTransfer.files[i];
            const row = addRow(file);
            uploadFile(file, row);
        }
    };

    /**
     * Prepares the files to be uploaded when they're added to the <input> element.
     *
     * @param {InputEvent} evt
     */
    const uploadFiles = (evt) => {
        const len = evt.target.files.length;
        // For each file, make a row, and upload the file.
        for (let i = 0; i < len; i++) {
            const file = evt.target.files[i];
            const row = addRow(file);
            uploadFile(file, row);
        }
    };

    /**
     * Opens up a "Select files" dialog window to allow users to select files to upload.
     *
     * @param {HTMLInputElement} target
     * @param {InputEvent} evt
     */
    const selectFiles = (target, evt) => {
        stopDefaultEvent(evt);
        target.click();
    };

    /* Handles the pasting function */
    window.addEventListener("paste", e => {
        const len = e.clipboardData.files.length;
        for (let i = 0; i < len; i++) {
            const file = e.clipboardData.files[i];
            const row = addRow(file);
            uploadFile(file, row);
        }
    });

    /* Verify recent files against storage so deleted uploads do not linger. */
    checkRecentUploads();
    window.addEventListener('focus', checkRecentUploads);
    const recentToggle = document.getElementById('recent-toggle');
    const recentList = document.getElementById('recent-list');
    if (recentToggle && recentList) {
        recentToggle.addEventListener('click', () => {
            recentList.hidden = !recentList.hidden;
            recentToggle.setAttribute('aria-expanded', String(!recentList.hidden));
            const label = recentList.hidden ? 'Show recent uploads' : 'Hide recent uploads';
            recentToggle.setAttribute('aria-label', label);
            recentToggle.title = label;
        });
    }

    const copyAllButton = document.getElementById('copy-all-btn');
    if (copyAllButton) {
        copyAllButton.addEventListener('click', () => {
            copyText(uploadedFiles.join('\n'), copyAllButton);
        });
    }

    const clearRecent = document.getElementById('recent-clear');
    if (clearRecent) {
        clearRecent.addEventListener('click', () => {
            saveRecent([]);
            renderRecent();
        });
    }

    /* Set up the event handlers for the <button>, <input> and the window itself
      */
    const state = {dragCount: 0};
    const uploadButton = document.getElementById('upload-btn');
    window.addEventListener('dragenter', (evt) => handleDrag(state, uploadButton, evt), false);
    window.addEventListener('dragleave', (evt) => handleDragAway(state, uploadButton, evt), false);
    window.addEventListener('drop', (evt) => handleDragAway(state, uploadButton, evt), false);
    window.addEventListener('dragover', stopDefaultEvent, false);

    const uploadInput = document.getElementById('upload-input');
    uploadInput.addEventListener('change', uploadFiles);
    uploadButton.addEventListener('click', (evt) => selectFiles(uploadInput, evt));
    uploadButton.addEventListener('drop', (evt) => handleDragDrop(state, uploadButton, evt), false);

    const pasteToggle = document.getElementById('paste-mode-toggle');
    const pasteEditor = document.getElementById('paste-editor');
    const pasteTitle = document.getElementById('paste-title');
    const pasteContent = document.getElementById('paste-content');
    const pasteStats = document.getElementById('paste-stats');
    const pasteUpload = document.getElementById('paste-upload');
    const pasteClear = document.getElementById('paste-clear');
    const pasteStatus = document.getElementById('paste-status');
    const pasteSizeError = 'pastes are limited to 1 MiB';

    const updatePasteStats = () => {
        const text = pasteContent.value;
        let lines = text.length ? 1 : 0;
        for (let i = 0; i < text.length; i++) {
            if (text[i] === '\n' || (text[i] === '\r' && text[i + 1] !== '\n')) {
                lines++;
            }
        }
        const bytes = new Blob([text]).size;
        pasteStats.textContent = `${text.length.toLocaleString()} characters · ${lines.toLocaleString()} lines · ${formatSize(bytes)}`;
        const uploading = pasteUpload.dataset.uploading === 'true';
        const tooLarge = bytes > PASTE_MAX_BYTES;
        pasteUpload.disabled = text.length === 0 || uploading || tooLarge;
        pasteClear.disabled = text.length === 0 || uploading;
        if (tooLarge) {
            pasteStatus.textContent = pasteSizeError;
        } else if (pasteStatus.textContent === pasteSizeError) {
            pasteStatus.textContent = '';
        }
    };

    pasteToggle.addEventListener('click', () => {
        pasteEditor.hidden = !pasteEditor.hidden;
        pasteToggle.setAttribute('aria-expanded', String(!pasteEditor.hidden));
        pasteToggle.textContent = pasteEditor.hidden ? 'paste text or code' : 'close paste mode';
        if (!pasteEditor.hidden) {
            pasteContent.focus();
        }
    });

    pasteContent.addEventListener('input', () => {
        pasteStatus.textContent = '';
        updatePasteStats();
    });

    pasteUpload.addEventListener('click', () => {
        const content = pasteContent.value;
        if (
            !content.length ||
            new Blob([content]).size > PASTE_MAX_BYTES ||
            pasteUpload.dataset.uploading === 'true'
        ) {
            return;
        }
        const title = pasteTitle.value.trim();
        const safeTitle = title.replace(/[\\/:*?"<>|\u0000-\u001f]/g, '-').replace(/[. ]+$/, '').trim() || 'untitled paste';
        const uploadName = /\.txt$/i.test(safeTitle) ? safeTitle : `${safeTitle}.txt`;
        const file = new File([content], uploadName, {type: 'text/plain;charset=utf-8'});
        const row = addRow(file);
        pasteUpload.dataset.uploading = 'true';
        pasteContent.readOnly = true;
        pasteTitle.disabled = true;
        pasteStatus.textContent = 'uploading…';
        updatePasteStats();
        uploadFile(file, row, (success) => {
            delete pasteUpload.dataset.uploading;
            pasteContent.readOnly = false;
            pasteTitle.disabled = false;
            if (success) {
                const rawUrl = row.dataset.fileUrl;
                const rawSegment = new URL(rawUrl, window.location.href).pathname.split('/').pop();
                const viewerUrl = new URL('paste.php', window.location.href);
                viewerUrl.searchParams.set('f', rawSegment);
                pasteContent.value = '';
                pasteStatus.textContent = 'uploaded — ';
                const viewerLink = document.createElement('a');
                viewerLink.href = viewerUrl.href;
                viewerLink.target = '_blank';
                viewerLink.rel = 'noopener';
                viewerLink.textContent = 'readable page';
                const rawLink = document.createElement('a');
                rawLink.href = rawUrl;
                rawLink.download = uploadName;
                rawLink.textContent = 'raw / download';
                pasteStatus.appendChild(viewerLink);
                pasteStatus.appendChild(document.createTextNode(' · '));
                pasteStatus.appendChild(rawLink);
            } else {
                pasteStatus.textContent = 'upload failed — your text is still here so you can retry';
            }
            updatePasteStats();
        });
    });

    pasteClear.addEventListener('click', () => {
        if (pasteUpload.dataset.uploading === 'true') {
            return;
        }
        pasteContent.value = '';
        pasteTitle.value = '';
        pasteStatus.textContent = '';
        updatePasteStats();
        pasteContent.focus();
    });

    pasteContent.addEventListener('keydown', (evt) => {
        if (evt.key === 'Escape') {
            pasteEditor.hidden = true;
            pasteToggle.setAttribute('aria-expanded', 'false');
            pasteToggle.textContent = 'paste text or code';
            pasteToggle.focus();
            return;
        }
        if ((evt.ctrlKey || evt.metaKey) && evt.key === 'Enter' && !pasteUpload.disabled) {
            evt.preventDefault();
            pasteUpload.click();
        }
    });
    updatePasteStats();
});
