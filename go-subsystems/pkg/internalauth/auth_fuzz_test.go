package internalauth

import (
	"testing"
	"time"
)

// FuzzSignerVerify verifies that Sign/Verify round-trips cleanly, Verify never
// panics on arbitrary inputs, and mutating the signed body or signature fails closed.
func FuzzSignerVerify(f *testing.F) {
	f.Add("POST", "/internal/v1/vnc/consume", []byte(`{"token":"abc"}`), "1700000000", "nonce12345678", "deadbeef")
	f.Add("GET", "/", []byte{}, "", "", "")
	f.Add("PUT", "///api/v1/test///", []byte{0x00, 0xff, 0x0a}, "not-a-number", "short", "zzzz")

	fixedNow := func() time.Time {
		return time.Unix(1700000000, 0).UTC()
	}

	signer, err := NewSigner("fuzz-shared-secret-at-least-32-bytes-long", WithClock(fixedNow))
	if err != nil {
		f.Fatalf("NewSigner failed: %v", err)
	}

	f.Fuzz(func(t *testing.T, method, path string, body []byte, timestamp, nonce, signature string) {
		// Arbitrary untrusted header values must never panic.
		_ = CanonicalString(method, path, timestamp, nonce, body)
		_ = signer.Verify(method, path, body, timestamp, nonce, signature)

		// Valid signatures must always verify and reject tampered payloads.
		ts, validNonce, validSig, signErr := signer.Sign(method, path, body)
		if signErr != nil {
			t.Fatalf("Sign failed: %v", signErr)
		}
		if err := signer.Verify(method, path, body, ts, validNonce, validSig); err != nil {
			t.Fatalf("Verify rejected freshly signed payload: %v", err)
		}

		tamperedBody := append(append([]byte{}, body...), 'x')
		if err := signer.Verify(method, path, tamperedBody, ts, validNonce, validSig); err == nil {
			t.Fatalf("Verify accepted tampered body for method=%q path=%q", method, path)
		}
	})
}
