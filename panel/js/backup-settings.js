const alphabet = 'qpzry9x8gf2tvdw0s3jn54khce6mua7l';

function encodeAgeKey(prefix, bytes) {
    const words = [];
    let bits = 0;
    let value = 0;
    for (const byte of bytes) {
        value = (value << 8) | byte;
        bits += 8;
        while (bits >= 5) {
            bits -= 5;
            words.push((value >>> bits) & 31);
        }
    }
    if (bits > 0) {
        words.push((value << (5 - bits)) & 31);
    }
    const chars = [...prefix].map((char) => char.charCodeAt(0));
    const generators = [0x3b6a57b2, 0x26508e6d, 0x1ea119fa, 0x3d4233dd, 0x2a1462b3];
    let checksum = 1;
    for (const word of [...chars.map((char) => char >> 5), 0, ...chars.map((char) => char & 31), ...words, 0, 0, 0, 0, 0, 0]) {
        const head = checksum >>> 25;
        checksum = ((checksum & 0x1ffffff) << 5) ^ word;
        for (const [bit, generator] of generators.entries()) {
            if ((head >>> bit) & 1) {
                checksum ^= generator;
            }
        }
    }
    checksum ^= 1;
    for (let bit = 25; bit >= 0; bit -= 5) {
        words.push((checksum >>> bit) & 31);
    }
    return prefix + '1' + words.map((word) => alphabet[word]).join('');
}

export async function createBackupKeyPair() {
    const algorithm = { name: 'X25519' };
    const pair = await crypto.subtle.generateKey(algorithm, true, ['deriveBits']);
    const publicKey = new Uint8Array(await crypto.subtle.exportKey('raw', pair.publicKey));
    const privateKey = await crypto.subtle.exportKey('jwk', pair.privateKey);
    const secret = Uint8Array.from(atob(privateKey.d.replaceAll('-', '+').replaceAll('_', '/')), (char) => char.charCodeAt(0));
    return {
        recipient: encodeAgeKey('age', publicKey),
        identity: encodeAgeKey('age-secret-key-', secret).toUpperCase(),
    };
}

const generate = document.getElementById('generate-backup-key');
const manual = document.getElementById('manual-key');
const form = document.getElementById('backup-form');
const picker = document.getElementById('verify-key');
const status = document.getElementById('backup-key-status');
const recipient = form.elements.recipient;
const confirmKey = form.elements.saved_key;
const submit = form.querySelector('button');
let expected;

function allowSave(allowed) {
    confirmKey.checked = false;
    confirmKey.disabled = submit.disabled = !allowed;
}

function reset(generated) {
    expected = null;
    recipient.value = picker.value = status.textContent = '';
    recipient.readOnly = generated;
    manual.parentElement.hidden = document.getElementById('verification').hidden = !generated;
    document.getElementById('existing-key-help').hidden = generated;
    allowSave(!generated);
}

async function digest(file) {
    return new Uint8Array(await crypto.subtle.digest('SHA-256', await file.arrayBuffer()));
}

manual.addEventListener('click', () => {
    reset(false);
    recipient.focus();
});

generate.parentElement.hidden = false;
generate.addEventListener('click', async () => {
    generate.disabled = true;
    reset(false);
    allowSave(false);
    try {
        const { recipient: key, identity } = await createBackupKeyPair();
        const file = new Blob(['# public key: ', key, '\n', identity, '\n'], { type: 'text/plain' });
        const hash = await digest(file);
        const link = document.createElement('a');
        link.href = URL.createObjectURL(file);
        link.download = 'mirza-backup.key';
        link.click();
        setTimeout(() => URL.revokeObjectURL(link.href), 1000);
        reset(true);
        expected = { hash, size: file.size };
        recipient.value = key;
        picker.focus();
    } catch {
        reset(false);
        status.textContent = generate.dataset.error;
    } finally {
        generate.disabled = false;
    }
});

picker.addEventListener('change', async () => {
    const file = picker.files[0];
    const target = expected;
    if (!target || !file) return;
    picker.disabled = true;
    allowSave(false);
    let matches = false;
    try {
        if (file.size === target.size) {
            const hash = await digest(file);
            matches = hash.every((byte, i) => byte === target.hash[i]);
        }
    } catch {
        // Unreadable files need a retry too.
    } finally {
        picker.disabled = false;
        picker.value = '';
    }
    if (expected !== target) return;
    allowSave(matches);
    status.textContent = matches ? picker.dataset.match : picker.dataset.wrong;
});
