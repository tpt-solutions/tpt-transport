// Offline QR fare ticket validator. Checks a ticket's signature and expiry with TPT's published public key.
// It does NOT check whether the ticket was already redeemed: that needs the online redeem call (see README.md).
// Node 18+, no dependencies.

import crypto from 'node:crypto';

const PREFIX = 'TPT1.';
// DER prefix for a raw 32-byte Ed25519 public key (SubjectPublicKeyInfo)
const SPKI_PREFIX = Buffer.from('302a300506032b6570032100', 'hex');

function b64urlDecode(s) {
  return Buffer.from(s.replace(/-/g, '+').replace(/_/g, '/'), 'base64');
}

export function verifyTicket(token, publicKeyBase64, now = Math.floor(Date.now() / 1000)) {
  if (!token.startsWith(PREFIX)) return { valid: false, reason: 'not a TPT ticket' };
  const parts = token.slice(PREFIX.length).split('.');
  if (parts.length !== 2) return { valid: false, reason: 'malformed ticket' };

  const payload = b64urlDecode(parts[0]);
  const signature = b64urlDecode(parts[1]);
  const raw = Buffer.from(publicKeyBase64, 'base64');
  if (raw.length !== 32) return { valid: false, reason: 'public key must be 32 bytes' };

  const key = crypto.createPublicKey({ key: Buffer.concat([SPKI_PREFIX, raw]), format: 'der', type: 'spki' });
  if (!crypto.verify(null, payload, key, signature)) return { valid: false, reason: 'signature does not match' };

  const data = JSON.parse(payload.toString('utf8'));
  if (data.v !== 1) return { valid: false, reason: 'unsupported ticket version' };
  if (now >= data.exp) return { valid: false, reason: 'expired', payload: data };
  return { valid: true, reason: 'valid', payload: data };
}

// Command line: TPT_PUBLIC_KEY=... node validate.mjs <token>
if (process.argv[1]?.endsWith('validate.mjs')) {
  const publicKey = process.env.TPT_PUBLIC_KEY;
  const token = process.argv[2];
  if (!publicKey || !token) {
    console.error('Usage: TPT_PUBLIC_KEY=<base64 public key> node validate.mjs <token>');
    process.exit(2);
  }
  const result = verifyTicket(token, publicKey);
  console.log(result.valid ? `VALID until ${new Date(result.payload.exp * 1000).toISOString()} (${result.payload.prod})` : `INVALID: ${result.reason}`);
  process.exit(result.valid ? 0 : 1);
}
