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

/* Index page: file uploads, chunked retry/resume, recent list and paste editor. */
(() => {
    const init = () => {
        const uploadForm = document.getElementById('upload-form');
        if (!uploadForm) {
            return;
        }
        uploadForm.classList.add('js');
        uploadForm.addEventListener('submit', (evt) => evt.preventDefault());

        /**
         * Only http(s) URLs may ever be placed in an href attribute.
         *
         * @param {*} value
         * @param {string} base
         * @return {URL|null}
         */
        const safeHttpUrl = (value, base) => {
            if (typeof value !== 'string' || value === '') {
                return null;
            }
            try {
                const url = new URL(value, base);
                return url.protocol === 'http:' || url.protocol === 'https:' ? url : null;
            } catch (error) {
                return null;
            }
        };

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

        /** UTF-8 byte length of a string, without allocating a Blob or Uint8Array. */
        const utf8ByteLength = (text) => {
            let bytes = 0;
            for (let i = 0; i < text.length; i++) {
                const code = text.charCodeAt(i);
                if (code < 0x80) {
                    bytes += 1;
                } else if (code < 0x800) {
                    bytes += 2;
                } else if (code >= 0xd800 && code <= 0xdbff && i + 1 < text.length) {
                    const next = text.charCodeAt(i + 1);
                    if (next >= 0xdc00 && next <= 0xdfff) {
                        bytes += 4;
                        i++;
                    } else {
                        bytes += 3;
                    }
                } else {
                    bytes += 3;
                }
            }
            return bytes;
        };

        /** Maximum file size in bytes, from the data attribute on the input. */
        const maxFileSize = () => {
            const input = document.getElementById('upload-input');
            const megabytes = input ? parseInt(input.dataset.maxSize, 10) : 0;
            return megabytes > 0 ? megabytes * 1024 * 1024 : 0;
        };

        /** How long a fresh upload lives, in seconds, from the page's own config. */
        const expireSeconds = () => {
            const select = document.getElementById('upload-expiry');
            const fromSeconds = select && select.dataset.defaultExpirySeconds
                ? parseInt(select.dataset.defaultExpirySeconds, 10)
                : parseInt(uploadForm.dataset.defaultExpirySeconds || '0', 10);
            if (Number.isFinite(fromSeconds) && fromSeconds > 0) {
                return fromSeconds;
            }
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

        /** Human-readable duration for an exact number of seconds. */
        const humanDuration = (seconds) => {
            if (seconds < 60) {
                return `${seconds} second${seconds === 1 ? '' : 's'}`;
            }
            if (seconds % 86400 === 0) {
                const days = seconds / 86400;
                return `${days} day${days === 1 ? '' : 's'}`;
            }
            if (seconds % 3600 === 0) {
                const hours = seconds / 3600;
                return `${hours} hour${hours === 1 ? '' : 's'}`;
            }
            const minutes = Math.round(seconds / 60);
            return `${minutes} minute${minutes === 1 ? '' : 's'}`;
        };

        /** Labels expiry options and disables anything longer than the server allows. */
        const initExpirySelect = () => {
            const select = document.getElementById('upload-expiry');
            if (!select) {
                return;
            }
            const defaultSeconds = parseInt(
                select.dataset.defaultExpirySeconds || uploadForm.dataset.defaultExpirySeconds || '0', 10
            );
            const maxSeconds = parseInt(
                select.dataset.maxExpirySeconds || uploadForm.dataset.maxExpirySeconds || '0', 10
            );
            for (const option of select.options) {
                const seconds = parseInt(option.dataset.seconds || '0', 10);
                if (option.value === '') {
                    option.textContent = defaultSeconds > 0
                        ? `default (${humanDuration(defaultSeconds)})`
                        : 'default';
                    continue;
                }
                if (seconds > 0) {
                    option.textContent = humanDuration(seconds);
                }
                if (maxSeconds > 0 && seconds > maxSeconds) {
                    option.disabled = true;
                }
            }
            const chosen = select.selectedOptions[0];
            if (chosen && chosen.disabled) {
                select.value = '';
            }
        };
        initExpirySelect();

        /** Chosen per-upload TTL token, or '' when the server default should apply. */
        const selectedExpiry = () => {
            const select = document.getElementById('upload-expiry');
            if (!select || !select.value) {
                return '';
            }
            const chosen = select.selectedOptions[0];
            return chosen && !chosen.disabled ? select.value : '';
        };

        /** @return {number} epoch milliseconds when a fresh upload will disappear */
        const fallbackExpiry = () => {
            const seconds = expireSeconds();
            return seconds ? Date.now() + seconds * 1000 : 0;
        };

        /** Prefers the server's expires_at (unix seconds) over a local guess. */
        const serverExpiry = (info) => {
            const seconds = Number(info && info.expires_at);
            if (Number.isFinite(seconds) && seconds > 0) {
                return seconds * 1000;
            }
            return fallbackExpiry();
        };

        /** @param {number} at epoch milliseconds */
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

    /**
     * Maximum size of a single request body, in bytes.
     *
     * Cloudflare rejects request bodies larger than 100 MB with a 413, so big
     * files are split into 90 MB chunks and stitched back together by the
     * server before they are registered.
     */
    const CHUNK_SIZE = 90 * 1024 * 1024;
    const MAX_ATTEMPTS = 3;
    const MAX_CONCURRENT = 2;
    const XHR_TIMEOUT = 120000;
    const CHUNK_TIMEOUT = 180000;
    const CHUNK_KEY = 'uguu-chunk-sessions';
    const CHUNK_TTL = 24 * 60 * 60 * 1000;
    const RECENT_KEY = 'uguu-recent';
    const RECENT_MAX = 8;
    const RECENT_CHECK_COOLDOWN = 10000;
    const pasteEditor = document.getElementById('paste-editor');
    const PASTE_MAX_BYTES = Math.max(
        1,
        parseInt(pasteEditor && pasteEditor.dataset.pasteMaxBytes, 10) || 1024 * 1024
    );

    let uploadedFiles = [];
    let uploadToastTimer = null;
    const pasteEligibilityByRow = new WeakMap();
    const copyState = new WeakMap();
    const recentParts = new WeakMap();
    const recentNodes = new Map();
    const progressState = new Map();
    const taskByRow = new Map();
    const uploadQueue = [];
    let activeCount = 0;
    let recentCheckInFlight = false;
    let lastRecentCheck = 0;

    const parseJsonSafe = (text) => {
        try {
            return JSON.parse(text);
        } catch (error) {
            return null;
        }
    };

    const statusDescription = (status) => {
        if (status === 413) {
            return 'File too big!';
        }
        if (status === 415) {
            return 'this file type is not allowed';
        }
        if (status === 429) {
            return 'too many requests, please wait a minute';
        }
        if (status === 507) {
            return 'not enough storage space right now';
        }
        if (status === 0) {
            return 'network error! the upload did not reach the server';
        }
        return `upload failed (HTTP ${status})`;
    };

    const isRetryable = (status) => (
        status === 0 || status === 408 || status === 429 || status >= 500
    );

    /** Creates a random id that ties all chunks of one upload together. */
    const makeChunkId = () => {
        const bytes = new Uint8Array(16);
        if (window.crypto && typeof window.crypto.getRandomValues === 'function') {
            window.crypto.getRandomValues(bytes);
        } else {
            for (let i = 0; i < bytes.length; i++) {
                bytes[i] = Math.floor(Math.random() * 256);
            }
        }
        let id = '';
        for (const byte of bytes) {
            id += byte.toString(16).padStart(2, '0');
        }
        return id;
    };

    /* Chunk sessions survive page reloads for the 24h the server keeps parts. */
    const readChunkSessions = () => {
        try {
            const parsed = JSON.parse(window.localStorage.getItem(CHUNK_KEY) || '[]');
            if (!Array.isArray(parsed)) {
                return [];
            }
            const cutoff = Date.now() - CHUNK_TTL;
            return parsed.filter((entry) => (
                entry &&
                typeof entry.id === 'string' && /^[a-f0-9]{8,64}$/.test(entry.id) &&
                typeof entry.name === 'string' &&
                Number.isFinite(Number(entry.size)) && Number(entry.size) > 0 &&
                Number.isInteger(entry.total) && entry.total > 1 &&
                Number.isInteger(entry.nextIndex) && entry.nextIndex > 0 && entry.nextIndex < entry.total &&
                Number(entry.updated) > cutoff
            ));
        } catch (error) {
            return [];
        }
    };

    const saveChunkSession = (session) => {
        const entries = readChunkSessions().filter((item) => item.id !== session.id);
        entries.unshift(Object.assign({}, session, {updated: Date.now()}));
        try {
            window.localStorage.setItem(CHUNK_KEY, JSON.stringify(entries.slice(0, 10)));
        } catch (error) {
            // Chunk resume is only a convenience.
        }
    };

    const removeChunkSession = (id) => {
        const entries = readChunkSessions().filter((item) => item.id !== id);
        try {
            if (entries.length) {
                window.localStorage.setItem(CHUNK_KEY, JSON.stringify(entries));
            } else {
                window.localStorage.removeItem(CHUNK_KEY);
            }
        } catch (error) {
            // Chunk resume is only a convenience.
        }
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

    /* Recent uploads: a convenience list that lives only in this browser. */
    const readRecent = () => {
        try {
            const parsed = JSON.parse(window.localStorage.getItem(RECENT_KEY) || '[]');
            return Array.isArray(parsed) ? parsed : [];
        } catch (error) {
            return [];
        }
    };

    const saveRecent = (entries) => {
        try {
            window.localStorage.setItem(RECENT_KEY, JSON.stringify(entries.slice(0, RECENT_MAX)));
        } catch (error) {
            // Private mode or a full quota: the list is only a convenience.
        }
    };

    const forgetUpload = (url) => {
        saveRecent(readRecent().filter((entry) => entry && entry.u !== url));
        renderRecent();
    };

    const createPastePageUrl = (fileUrl) => {
        const uploadedUrl = safeHttpUrl(fileUrl, window.location.href);
        if (!uploadedUrl || !uploadedUrl.pathname.startsWith('/files/')) {
            return null;
        }
        const filename = uploadedUrl.pathname.split('/').pop();
        if (!filename) {
            return null;
        }
        const pasteUrl = safeHttpUrl('/paste.php', window.location.href);
        if (!pasteUrl) {
            return null;
        }
        pasteUrl.searchParams.set('f', filename);
        return pasteUrl.href;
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
     * Copies text to the clipboard without a selection hack where possible.
     * A per-button version guard prevents stale async completions from
     * overwriting a newer copy state or clobbering another button's label.
     */
    const copyText = (text, button) => {
        let state = null;
        let version = 0;
        if (button) {
            state = copyState.get(button) || {version: 0, timer: null, original: null};
            copyState.set(button, state);
            version = ++state.version;
            window.clearTimeout(state.timer);
            if (state.original === null && button.textContent.trim()) {
                state.original = button.textContent;
            }
        }

        const flash = () => {
            if (!state || state.version !== version || !button.isConnected) {
                return;
            }
            button.classList.add('copied');
            if (state.original) {
                button.textContent = 'copied!';
            } else {
                button.title = 'copied!';
            }
            state.timer = window.setTimeout(() => {
                if (state.version !== version || !button.isConnected) {
                    return;
                }
                if (state.original) {
                    button.textContent = state.original;
                } else {
                    button.title = 'copy link';
                }
                button.classList.remove('copied');
                state.original = null;
            }, 1500);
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
            } catch (error) {
                // Nothing else we can do here.
            }
            textarea.remove();
            flash();
        };

        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(text).then(flash).catch(fallback);
        } else {
            fallback();
        }
    };

    /**
     * Shows a QR code under a row and toggles it on later clicks.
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
                } catch (error) {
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
        return button;
    };

    /**
     * Adds "already stored", expiry and action details below a finished row.
     *
     * @param {HTMLElement} row
     * @param {Object} info one entry from the server's files array
     * @return {HTMLElement} the meta line, so callers can add more to it
     */
    const addResultMeta = (row, info) => {
        const meta = document.createElement('span');
        meta.className = 'file-meta';

        if (info.dupe) {
            const badge = document.createElement('span');
            badge.className = 'file-badge';
            badge.textContent = 'already stored';
            meta.appendChild(badge);
        }

        const at = serverExpiry(info);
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
     * Creates or updates one recent-upload row while preserving its element
     * (and therefore keyboard focus on its action buttons).
     */
    const createRecentItem = (entry) => {
        const item = document.createElement('li');

        const link = document.createElement('a');
        link.className = 'recent-name';
        link.target = '_blank';
        link.rel = 'noopener noreferrer';
        link.addEventListener('click', (evt) => {
            if (!safeHttpUrl(link.getAttribute('href'), window.location.href)) {
                evt.preventDefault();
            }
        });

        const meta = document.createElement('span');
        meta.className = 'recent-meta';

        const actions = document.createElement('span');
        actions.className = 'recent-actions';

        const copy = document.createElement('button');
        copy.type = 'button';
        copy.className = 'upload-clipboard-btn';
        copy.textContent = 'copy';
        copy.addEventListener('click', () => copyText(item.dataset.recentUrl, copy));
        actions.appendChild(copy);

        const qr = addQrButton(actions, item, entry.u);

        const del = document.createElement('button');
        del.type = 'button';
        del.className = 'qr-toggle danger';
        del.textContent = 'delete';
        del.title = 'delete this file now';
        del.addEventListener('click', () => {
            const currentUrl = item.dataset.recentUrl;
            deleteUpload(entry.x, () => {
                forgetResultUpload(currentUrl);
                forgetUpload(currentUrl);
                showUploadToast('file deleted');
            });
        });
        actions.appendChild(del);

        item.appendChild(link);
        item.appendChild(meta);
        item.appendChild(actions);
        recentParts.set(item, {link, meta, actions, copy, qr, del, pasteLink: null});
        return item;
    };

    const updateRecentItem = (item, entry) => {
        const parts = recentParts.get(item);
        if (!parts) {
            return;
        }
        const validUrl = safeHttpUrl(entry.u, window.location.href);
        const href = validUrl ? validUrl.href : '';
        item.dataset.recentUrl = entry.u;

        const name = entry.n || entry.u.replace(/^https?:\/\//, '');
        if (parts.link.textContent !== name) {
            parts.link.textContent = name;
        }
        if (parts.link.getAttribute('href') !== href) {
            parts.link.setAttribute('href', href);
        }
        if (parts.link.title !== entry.u) {
            parts.link.title = entry.u;
        }

        const metaParts = [];
        if (entry.s) {
            metaParts.push(formatSize(entry.s));
        }
        if (entry.e) {
            metaParts.push(describeExpiry(entry.e));
        }
        const metaText = metaParts.join(' · ');
        if (parts.meta.textContent !== metaText) {
            parts.meta.textContent = metaText;
        }

        const pasteUrl = (entry.p === true || isLegacyPasteCandidate(entry))
            ? createPastePageUrl(entry.u)
            : null;
        if (pasteUrl && !parts.pasteLink) {
            const viewPaste = document.createElement('a');
            viewPaste.className = 'paste-page-link';
            viewPaste.href = pasteUrl;
            viewPaste.target = '_blank';
            viewPaste.rel = 'noopener noreferrer';
            viewPaste.textContent = 'view paste page';
            parts.actions.insertBefore(viewPaste, parts.qr);
            parts.pasteLink = viewPaste;
        } else if (pasteUrl && parts.pasteLink) {
            if (parts.pasteLink.href !== pasteUrl) {
                parts.pasteLink.href = pasteUrl;
            }
        } else if (!pasteUrl && parts.pasteLink) {
            parts.pasteLink.remove();
            parts.pasteLink = null;
        }

        if (entry.x && !parts.del.isConnected) {
            parts.actions.appendChild(parts.del);
        } else if (!entry.x && parts.del.isConnected) {
            parts.del.remove();
        }
    };

    /** Rebuilds the "recent uploads" panel incrementally from localStorage. */
    const renderRecent = () => {
        const section = document.getElementById('recent-uploads');
        const list = document.getElementById('recent-list');
        if (!section || !list) {
            return;
        }

        const now = Date.now();
        const entries = readRecent().filter(
            (entry) => entry && safeHttpUrl(entry.u, window.location.href) && (!entry.e || entry.e > now)
        );
        saveRecent(entries);

        const recentCount = document.getElementById('recent-count');
        if (recentCount) {
            recentCount.textContent = String(entries.length);
            recentCount.hidden = entries.length === 0;
        }
        if (!entries.length) {
            for (const node of recentNodes.values()) {
                node.remove();
            }
            recentNodes.clear();
            section.hidden = true;
            return;
        }

        const recentToggle = document.getElementById('recent-toggle');
        if (recentToggle) {
            const label = list.hidden ? 'show recent uploads' : 'hide recent uploads';
            recentToggle.setAttribute('aria-label', label);
            recentToggle.title = label;
        }

        const wanted = new Set(entries.map((entry) => entry.u));
        for (const [url, node] of recentNodes) {
            if (!wanted.has(url)) {
                node.remove();
                recentNodes.delete(url);
            }
        }
        entries.forEach((entry, index) => {
            let item = recentNodes.get(entry.u);
            if (!item) {
                item = createRecentItem(entry);
                recentNodes.set(entry.u, item);
            }
            updateRecentItem(item, entry);
            if (list.children[index] !== item) {
                list.insertBefore(item, list.children[index] || null);
            }
        });

        section.hidden = false;
    };

    /** Records a finished upload in the browser-local list. */
    const rememberUpload = (url, info, name) => {
        const entries = readRecent().filter((entry) => entry && entry.u !== url);
        entries.unshift({
            u: url,
            n: name || '',
            s: info.size || 0,
            e: serverExpiry(info),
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

    /** Replaces the drop zone label without destroying its icon and hint. */
    const setDropText = (button, text) => {
        if (!button) {
            return;
        }
        const title = button.querySelector('.dropzone-title');
        if (title) {
            title.textContent = text;
        } else {
            button.textContent = text;
        }
    };

    /** rAF-throttled progress updates: one DOM write per frame per row. */
    const clearProgress = (row) => {
        const state = progressState.get(row);
        if (state) {
            if (state.frame) {
                window.cancelAnimationFrame(state.frame);
            }
            progressState.delete(row);
        }
    };

    const scheduleProgress = (row, percent) => {
        const value = Math.max(0, Math.min(100, Math.round(percent)));
        let state = progressState.get(row);
        if (!state) {
            state = {percent: value, frame: 0};
            progressState.set(row, state);
        } else {
            state.percent = value;
        }
        if (state.frame) {
            return;
        }
        state.frame = window.requestAnimationFrame(() => {
            const current = progressState.get(row);
            if (!current) {
                return;
            }
            current.frame = 0;
            const bar = row.querySelector('.file-progress');
            const indicator = row.querySelector('.progress-percent');
            if (bar) {
                bar.setAttribute('value', String(current.percent));
            }
            if (indicator) {
                indicator.textContent = `${current.percent}%`;
            }
        });
    };

    /** Replaces the progress indicator of a row with an error message. */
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
    };

    /** Sets up the elements inside file upload rows. */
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

        const cancel = document.createElement('button');
        cancel.type = 'button';
        cancel.className = 'cancel-upload';
        cancel.textContent = 'cancel';
        cancel.title = 'cancel this upload';
        cancel.addEventListener('click', () => cancelTaskByRow(row));

        row.appendChild(name);
        row.appendChild(size);
        row.appendChild(progressBar);
        row.appendChild(progressIndicator);
        row.appendChild(cancel);

        const fileList = document.getElementById('upload-filelist');
        if (fileList) {
            fileList.appendChild(row);
        }
        return row;
    };

    /** Creates a button that copies all links from successfully uploaded files. */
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

    /** Removes a deleted upload from the current results and updates Copy All. */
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

    /** Null-safe teardown of progress/cancel controls for a finished row. */
    const teardownRow = (row) => {
        clearProgress(row);
        for (const selector of ['.file-progress', '.progress-percent', '.cancel-upload']) {
            const node = row.querySelector(selector);
            if (node) {
                node.remove();
            }
        }
    };

    /** Renders the server's final upload response; returns true on success. */
    const renderUploadResult = (task, response) => {
        const row = task.row;
        const url = document.createElement('span');
        url.className = 'file-url';
        row.appendChild(url);

        const info = response && response.files && response.files[0];
        const fileUrl = info ? safeHttpUrl(info.url, window.location.href) : null;
        if (!fileUrl) {
            url.remove();
            const description = response && response.description
                ? response.description
                : 'Invalid server response';
            showRowError(row, `Error: ${description}`);
            return false;
        }

        const href = fileUrl.href;
        row.dataset.fileUrl = href;
        const link = document.createElement('a');
        link.textContent = href.replace(/^https?:\/\//, '');
        link.href = href;
        link.target = '_blank';
        link.rel = 'noopener noreferrer';
        url.appendChild(link);
        uploadedFiles.push(href);
        updateUploadResultsHeader();

        const copy = document.createElement('button');
        copy.type = 'button';
        copy.className = 'upload-clipboard-btn';
        copy.textContent = 'copy';
        copy.setAttribute('aria-label', 'Copy link');
        copy.title = 'Copy link';
        copy.addEventListener('click', () => copyText(href, copy));
        url.appendChild(copy);

        const meta = addResultMeta(row, info);
        addQrButton(meta, row, href);
        if (info.delete && info.delete.token) {
            const del = document.createElement('button');
            del.type = 'button';
            del.className = 'qr-toggle danger';
            del.textContent = 'delete';
            del.title = 'delete this file now';
            del.addEventListener('click', () => {
                deleteUpload(info.delete.token, () => {
                    forgetResultUpload(href);
                    forgetUpload(href);
                    row.remove();
                    showUploadToast('file deleted');
                });
            });
            meta.appendChild(del);
        }

        const nameEl = row.querySelector('.file-name');
        rememberUpload(href, info, nameEl ? nameEl.textContent : '');
        const pasteEligibility = pasteEligibilityByRow.get(row);
        if (pasteEligibility) {
            pasteEligibility.then((eligible) => {
                const pasteUrl = eligible ? createPastePageUrl(href) : null;
                if (!pasteUrl || !row.isConnected) {
                    return;
                }
                const viewPaste = document.createElement('a');
                viewPaste.className = 'paste-page-link';
                viewPaste.href = pasteUrl;
                viewPaste.target = '_blank';
                viewPaste.rel = 'noopener noreferrer';
                viewPaste.textContent = 'view paste page';
                url.appendChild(document.createTextNode(' · '));
                url.appendChild(viewPaste);
                markRecentPasteEligible(href);
            }).catch(() => {
                // Paste detection is optional.
            });
        }
        return true;
    };

    /** Sends one chunk (or a whole small file); retryable failures are resolved, not thrown. */
    const sendPart = (task, meta, index, total) => new Promise((resolve) => {
        if (task.cancelled) {
            resolve({ok: false, cancelled: true, description: 'upload cancelled'});
            return;
        }
        const size = task.file.size;
        const start = meta ? index * CHUNK_SIZE : 0;
        const end = Math.min(size, start + CHUNK_SIZE);
        const blob = meta ? task.file.slice(start, end) : task.file;

        const xhr = new XMLHttpRequest();
        task.xhr = xhr;
        xhr.open('POST', 'upload.php');
        xhr.timeout = meta ? CHUNK_TIMEOUT : XHR_TIMEOUT;

        xhr.upload.onprogress = (evt) => {
            if (!evt.lengthComputable) {
                return;
            }
            const progress = meta
                ? ((start + evt.loaded) / size) * 100
                : (evt.loaded / (evt.total || size)) * 100;
            scheduleProgress(task.row, progress);
        };

        const done = (outcome) => {
            if (task.xhr === xhr) {
                task.xhr = null;
            }
            resolve(outcome);
        };

        xhr.addEventListener('load', () => {
            const response = parseJsonSafe(xhr.responseText);
            if (xhr.status >= 200 && xhr.status < 300 && response && response.success !== false) {
                done({ok: true, status: xhr.status, response: response});
            } else {
                const description = response && response.description
                    ? response.description
                    : statusDescription(xhr.status);
                done({
                    ok: false,
                    status: xhr.status,
                    description: description,
                    retryable: isRetryable(xhr.status)
                });
            }
        });
        xhr.addEventListener('error', () => done({
            ok: false, status: 0, description: statusDescription(0), retryable: true
        }));
        xhr.addEventListener('timeout', () => done({
            ok: false, status: 0, description: 'upload timed out, retrying…', retryable: true
        }));
        xhr.addEventListener('abort', () => done({
            ok: false, cancelled: true, description: 'upload cancelled'
        }));

        const form = new FormData();
        form.append('files[]', blob, task.file.name);
        const expire = selectedExpiry();
        if (expire) {
            form.append('expire', expire);
        }
        if (meta) {
            const chunk = {
                id: meta.id,
                index: index,
                total: total,
                name: task.file.name,
                type: task.file.type || 'application/octet-stream',
                size: size
            };
            if (expire) {
                chunk.expire = expire;
            }
            form.append('uguu_chunk', JSON.stringify(chunk));
        }
        try {
            xhr.send(form);
        } catch (error) {
            done({ok: false, status: 0, description: 'could not start upload', retryable: false});
        }
    });

    /** Waits before a retry, waking immediately when the upload is cancelled. */
    const waitBeforeRetry = (task, ms) => new Promise((resolve) => {
        let timer = null;
        task.wake = () => {
            window.clearTimeout(timer);
            task.wake = null;
            resolve();
        };
        timer = window.setTimeout(() => {
            task.wake = null;
            resolve();
        }, ms);
    });

    const finishTask = (task, success, response, description) => {
        if (task.done) {
            return;
        }
        task.done = true;
        taskByRow.delete(task.row);
        teardownRow(task.row);
        let ok = false;
        if (success) {
            ok = renderUploadResult(task, response);
        } else {
            showRowError(task.row, description || 'upload failed');
        }
        if (task.started) {
            activeCount--;
        }
        if (typeof task.onComplete === 'function') {
            try {
                task.onComplete(ok);
            } catch (error) {
                // The editor unlock is also guarded inside its own callback.
            }
        }
        pumpQueue();
    };

    const runUpload = async (task) => {
        const limit = maxFileSize();
        if (limit > 0 && task.file.size > limit) {
            finishTask(task, false, null, `too big, the limit is ${formatSize(limit)}`);
            return;
        }
        if (task.file.size === 0) {
            finishTask(task, false, null, 'empty file');
            return;
        }

        const total = Math.max(1, Math.ceil(task.file.size / CHUNK_SIZE));
        let meta = null;
        let startIndex = 0;
        if (total > 1) {
            const session = readChunkSessions().find((item) => (
                item.name === task.file.name &&
                Number(item.size) === task.file.size &&
                item.total === total
            ));
            if (session) {
                meta = {id: session.id};
                startIndex = session.nextIndex;
                showUploadToast(`resuming ${task.file.name} from chunk ${startIndex + 1}`);
            } else {
                meta = {id: makeChunkId()};
            }
        }

        let finalResponse = null;
        try {
            for (let index = startIndex; index < total; index++) {
                let result = null;
                for (let attempt = 0; attempt < MAX_ATTEMPTS; attempt++) {
                    result = await sendPart(task, meta, index, total);
                    if (task.cancelled) {
                        finishTask(task, false, null, 'upload cancelled');
                        return;
                    }
                    if (result.ok) {
                        break;
                    }
                    if (!result.retryable || attempt === MAX_ATTEMPTS - 1) {
                        finishTask(task, false, null, result.description);
                        return;
                    }
                    const delay = result.status === 429
                        ? (attempt + 1) * 3000
                        : 1000 * Math.pow(2, attempt);
                    await waitBeforeRetry(task, delay);
                    if (task.cancelled) {
                        finishTask(task, false, null, 'upload cancelled');
                        return;
                    }
                }
                if (!result || !result.ok) {
                    finishTask(task, false, null, result ? result.description : 'upload failed');
                    return;
                }
                if (meta && index + 1 < total) {
                    saveChunkSession({
                        id: meta.id,
                        name: task.file.name,
                        size: task.file.size,
                        type: task.file.type || 'application/octet-stream',
                        total: total,
                        nextIndex: index + 1
                    });
                } else if (meta) {
                    removeChunkSession(meta.id);
                }
                finalResponse = result.response;
            }
            finishTask(task, true, finalResponse, null);
        } catch (error) {
            finishTask(task, false, null, 'network error! the upload did not reach the server');
        }
    };

    const cancelTaskByRow = (row) => {
        const task = taskByRow.get(row);
        if (!task || task.done) {
            return;
        }
        task.cancelled = true;
        if (task.xhr) {
            task.xhr.abort();
        }
        if (task.wake) {
            task.wake();
        }
        finishTask(task, false, null, 'upload cancelled');
    };

    const pumpQueue = () => {
        while (activeCount < MAX_CONCURRENT && uploadQueue.length) {
            const task = uploadQueue.shift();
            if (task.done || task.cancelled) {
                continue;
            }
            task.started = true;
            activeCount++;
            runUpload(task);
        }
    };

    const enqueueUpload = (file, row, onComplete) => {
        const task = {file: file, row: row, onComplete: onComplete, cancelled: false, done: false, started: false, xhr: null, wake: null};
        taskByRow.set(row, task);
        uploadQueue.push(task);
        pumpQueue();
        return task;
    };

    const enqueueFiles = (files) => {
        for (const file of Array.from(files || [])) {
            enqueueUpload(file, addRow(file), null);
        }
    };

    const stopDefaultEvent = (evt) => {
        evt.stopPropagation();
        evt.preventDefault();
    };

    const hasDragFiles = (evt) => (
        evt.dataTransfer &&
        Array.from(evt.dataTransfer.types || []).includes('Files')
    );

    /* Drag counter is clamped and reset on window exit, drop and dragend so
       the drop zone label can never get stuck in the "drop it here" state. */
    const dragState = {dragCount: 0};
    const uploadButton = document.getElementById('upload-btn');
    const uploadInput = document.getElementById('upload-input');
    const restoreDropText = () => {
        dragState.dragCount = 0;
        setDropText(uploadButton, 'drop or paste file(s) here');
    };

    window.addEventListener('dragenter', (evt) => {
        if (!hasDragFiles(evt)) {
            return;
        }
        stopDefaultEvent(evt);
        dragState.dragCount = Math.max(0, dragState.dragCount) + 1;
        if (dragState.dragCount === 1) {
            setDropText(uploadButton, 'drop it here~');
        }
    }, false);

    window.addEventListener('dragleave', (evt) => {
        if (!hasDragFiles(evt) && evt.type !== 'drop') {
            return;
        }
        stopDefaultEvent(evt);
        dragState.dragCount = Math.max(0, dragState.dragCount - 1);
        if (dragState.dragCount === 0 || evt.relatedTarget === null) {
            restoreDropText();
        }
    }, false);

    window.addEventListener('dragover', (evt) => {
        if (hasDragFiles(evt)) {
            stopDefaultEvent(evt);
        }
    }, false);

    window.addEventListener('dragend', restoreDropText, false);

    window.addEventListener('drop', (evt) => {
        stopDefaultEvent(evt);
        restoreDropText();
        if (evt.dataTransfer && evt.dataTransfer.files && evt.dataTransfer.files.length) {
            enqueueFiles(evt.dataTransfer.files);
        }
    }, false);

    /* Pastes into a text field must keep their normal text-paste behavior. */
    window.addEventListener('paste', (evt) => {
        const target = evt.target;
        if (target && target.nodeType === 1 && typeof target.closest === 'function' &&
            target.closest('input, textarea, select, [contenteditable="true"], [contenteditable=""]')) {
            return;
        }
        const files = evt.clipboardData && evt.clipboardData.files;
        if (files && files.length) {
            evt.preventDefault();
            enqueueFiles(files);
        }
    });

    if (uploadInput) {
        uploadInput.addEventListener('change', (evt) => {
            enqueueFiles(evt.target.files);
            // Allow selecting the same file again after a retry or resume.
            uploadInput.value = '';
        });
    }
    if (uploadButton && uploadInput) {
        uploadButton.addEventListener('click', (evt) => {
            stopDefaultEvent(evt);
            uploadInput.click();
        });
    }

    /* Verify recent files against storage so deleted uploads do not linger. */
    checkRecentUploads();
    window.addEventListener('focus', checkRecentUploads);
    const recentToggle = document.getElementById('recent-toggle');
    const recentList = document.getElementById('recent-list');
    if (recentToggle && recentList) {
        recentToggle.addEventListener('click', () => {
            recentList.hidden = !recentList.hidden;
            recentToggle.setAttribute('aria-expanded', String(!recentList.hidden));
            const label = recentList.hidden ? 'show recent uploads' : 'hide recent uploads';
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

    /* Paste editor (revealed only by clicking the mascot) */
    const mascotButton = document.getElementById('mascot-button');
    const pasteTitle = document.getElementById('paste-title');
    const pasteContent = document.getElementById('paste-content');
    const pasteStats = document.getElementById('paste-stats');
    const pasteUpload = document.getElementById('paste-upload');
    const pasteClear = document.getElementById('paste-clear');
    const pasteStatus = document.getElementById('paste-status');
    const pasteSizeError = `pastes are limited to ${formatSize(PASTE_MAX_BYTES)}`;
    let statsTimer = null;

    const renderPasteStats = () => {
        statsTimer = null;
        if (!pasteStats || !pasteContent) {
            return;
        }
        const text = pasteContent.value;
        let lines = text.length ? 1 : 0;
        for (let i = 0; i < text.length; i++) {
            if (text[i] === '\n' || (text[i] === '\r' && text[i + 1] !== '\n')) {
                lines++;
            }
        }
        pasteStats.textContent = `${text.length.toLocaleString()} characters · ${lines.toLocaleString()} lines · ${formatSize(utf8ByteLength(text))}`;
    };

    const syncPasteControls = () => {
        if (!pasteContent || !pasteUpload || !pasteClear) {
            return;
        }
        const text = pasteContent.value;
        const uploading = pasteUpload.dataset.uploading === 'true';
        const tooLarge = utf8ByteLength(text) > PASTE_MAX_BYTES;
        pasteUpload.disabled = text.length === 0 || uploading || tooLarge;
        pasteClear.disabled = text.length === 0 || uploading;
        if (tooLarge) {
            pasteStatus.textContent = pasteSizeError;
        } else if (pasteStatus.textContent === pasteSizeError) {
            pasteStatus.textContent = '';
        }
    };

    /* Debounced stats text; control state stays accurate on every keystroke. */
    const schedulePasteStats = () => {
        syncPasteControls();
        window.clearTimeout(statsTimer);
        statsTimer = window.setTimeout(renderPasteStats, 120);
    };

    if (mascotButton) {
        mascotButton.addEventListener('animationend', () => {
            mascotButton.classList.remove('mascot-pressed');
        });
        mascotButton.addEventListener('click', () => {
            mascotButton.classList.remove('mascot-pressed');
            // Force a reflow so quick repeated clicks replay the press animation.
            void mascotButton.offsetWidth;
            mascotButton.classList.add('mascot-pressed');
            if (!pasteEditor || !pasteContent || !pasteUpload || !pasteClear) {
                return;
            }
            pasteEditor.hidden = !pasteEditor.hidden;
            if (!pasteEditor.hidden) {
                pasteContent.focus();
            }
        });
    }

    if (pasteEditor && pasteContent && pasteUpload && pasteClear) {
        const unlockPasteEditor = () => {
            delete pasteUpload.dataset.uploading;
            pasteContent.readOnly = false;
            pasteTitle.disabled = false;
        };

        pasteContent.addEventListener('input', () => {
            pasteStatus.textContent = '';
            schedulePasteStats();
        });

        pasteUpload.addEventListener('click', () => {
            if (pasteUpload.dataset.uploading === 'true') {
                return;
            }
            let file = null;
            let uploadName = 'untitled paste.txt';
            try {
                const content = pasteContent.value;
                if (!content.length || utf8ByteLength(content) > PASTE_MAX_BYTES) {
                    return;
                }
                const title = pasteTitle.value.trim();
                const safeTitle = title.replace(/[\\/:*?"<>|\u0000-\u001f]/g, '-').replace(/[. ]+$/, '').trim() || 'untitled paste';
                uploadName = /\.txt$/i.test(safeTitle) ? safeTitle : `${safeTitle}.txt`;
                file = new File([content], uploadName, {type: 'text/plain;charset=utf-8'});
                const row = addRow(file);
                pasteUpload.dataset.uploading = 'true';
                pasteContent.readOnly = true;
                pasteTitle.disabled = true;
                pasteStatus.textContent = 'uploading…';
                syncPasteControls();
                enqueueUpload(file, row, (success) => {
                    try {
                        if (success) {
                            const rawUrl = safeHttpUrl(row.dataset.fileUrl, window.location.href);
                            const rawSegment = rawUrl ? rawUrl.pathname.split('/').pop() : '';
                            const viewerUrl = safeHttpUrl('/paste.php', window.location.href);
                            if (!rawUrl || !rawSegment || !viewerUrl) {
                                pasteStatus.textContent = 'upload failed — your text is still here so you can retry';
                                return;
                            }
                            viewerUrl.searchParams.set('f', rawSegment);
                            pasteContent.value = '';
                            pasteStatus.textContent = 'uploaded — ';
                            const viewerLink = document.createElement('a');
                            viewerLink.href = viewerUrl.href;
                            viewerLink.target = '_blank';
                            viewerLink.rel = 'noopener noreferrer';
                            viewerLink.textContent = 'readable page';
                            const rawLink = document.createElement('a');
                            rawLink.href = rawUrl.href;
                            rawLink.download = uploadName;
                            rawLink.textContent = 'raw / download';
                            pasteStatus.appendChild(viewerLink);
                            pasteStatus.appendChild(document.createTextNode(' · '));
                            pasteStatus.appendChild(rawLink);
                        } else {
                            pasteStatus.textContent = 'upload failed — your text is still here so you can retry';
                        }
                    } finally {
                        unlockPasteEditor();
                        schedulePasteStats();
                    }
                });
            } catch (error) {
                unlockPasteEditor();
                pasteStatus.textContent = 'upload failed — your text is still here so you can retry';
                schedulePasteStats();
            }
        });

        pasteClear.addEventListener('click', () => {
            if (pasteUpload.dataset.uploading === 'true') {
                return;
            }
            pasteContent.value = '';
            pasteTitle.value = '';
            pasteStatus.textContent = '';
            schedulePasteStats();
            renderPasteStats();
            pasteContent.focus();
        });

        pasteContent.addEventListener('keydown', (evt) => {
            if (evt.key === 'Escape') {
                pasteEditor.hidden = true;
                if (mascotButton) {
                    mascotButton.focus();
                }
                return;
            }
            if ((evt.ctrlKey || evt.metaKey) && evt.key === 'Enter' && !pasteUpload.disabled) {
                evt.preventDefault();
                pasteUpload.click();
            }
        });
        renderPasteStats();
        syncPasteControls();
    }
    };
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init, {once: true});
    } else {
        init();
    }
})();
