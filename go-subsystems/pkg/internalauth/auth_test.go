package internalauth

import (
	"crypto/hmac"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
	"time"
)

func TestNewSigner_FailClosedOnEmptySecret(t *testing.T) {
	t.Parallel()

	for _, secret := range []string{"", "   ", "\t\n"} {
		if _, err := NewSigner(secret); !errors.Is(err, ErrEmptySecret) {
			t.Fatalf("NewSigner(%q) = %v, want ErrEmptySecret", secret, err)
		}
	}
}

func TestSigner_DeterministicVectorAndVerify(t *testing.T) {
	t.Parallel()

	fixedTime := time.Unix(1735200000, 0).UTC()
	secret := "test-internal-secret-value"
	body := []byte(`{"token":"abc123","origin":"https://console.example.com"}`)

	signer, err := NewSigner(
		secret,
		WithClock(func() time.Time { return fixedTime }),
		WithNonceGenerator(func() (string, error) { return "0123456789abcdef0123456789abcdef", nil }),
	)
	if err != nil {
		t.Fatalf("NewSigner failed: %v", err)
	}

	req := httptest.NewRequest(http.MethodPost, "http://127.0.0.1:8000/api/internal/v1/vnc/consume", strings.NewReader(string(body)))
	if err := signer.SignRequest(req, body); err != nil {
		t.Fatalf("SignRequest failed: %v", err)
	}

	// Verify against independently computed canonical HMAC.
	bodyHash := sha256.Sum256(body)
	expectedPayload := "POST\n/api/internal/v1/vnc/consume\n1735200000\n0123456789abcdef0123456789abcdef\n" + hex.EncodeToString(bodyHash[:])
	mac := hmac.New(sha256.New, []byte(secret))
	_, _ = mac.Write([]byte(expectedPayload))
	expectedSig := hex.EncodeToString(mac.Sum(nil))

	if got := req.Header.Get(HeaderSignature); got != expectedSig {
		t.Fatalf("signature mismatch:\n got: %s\nwant: %s", got, expectedSig)
	}
	if err := signer.VerifyRequest(req, body); err != nil {
		t.Fatalf("VerifyRequest failed on valid request: %v", err)
	}

	// Tampered body must fail.
	if err := signer.VerifyRequest(req, []byte(`{"token":"tampered"}`)); !errors.Is(err, ErrInvalidSignature) {
		t.Fatalf("expected ErrInvalidSignature for tampered body, got %v", err)
	}

	// Tampered path must fail.
	tamperedPathReq := req.Clone(req.Context())
	tamperedPathReq.URL.Path = "/api/internal/v1/vnc/refresh"
	if err := signer.VerifyRequest(tamperedPathReq, body); !errors.Is(err, ErrInvalidSignature) {
		t.Fatalf("expected ErrInvalidSignature for tampered path, got %v", err)
	}
}

func TestSigner_ClockSkewWindow(t *testing.T) {
	t.Parallel()

	base := time.Unix(1735200000, 0).UTC()
	signer, err := NewSigner("skew-secret", WithClock(func() time.Time { return base }))
	if err != nil {
		t.Fatalf("NewSigner failed: %v", err)
	}

	body := []byte(`{}`)
	ts, nonce, sig, err := signer.Sign(http.MethodPost, "/api/internal/v1/vnc/consume", body)
	if err != nil {
		t.Fatalf("Sign failed: %v", err)
	}

	// +60s boundary passes.
	atPlus60, _ := NewSigner("skew-secret", WithClock(func() time.Time { return base.Add(60 * time.Second) }))
	if err := atPlus60.Verify(http.MethodPost, "/api/internal/v1/vnc/consume", body, ts, nonce, sig); err != nil {
		t.Fatalf("expected +60s to pass, got %v", err)
	}

	// +61s fails with ErrClockSkew.
	atPlus61, _ := NewSigner("skew-secret", WithClock(func() time.Time { return base.Add(61 * time.Second) }))
	if err := atPlus61.Verify(http.MethodPost, "/api/internal/v1/vnc/consume", body, ts, nonce, sig); !errors.Is(err, ErrClockSkew) {
		t.Fatalf("expected ErrClockSkew at +61s, got %v", err)
	}

	// -61s fails with ErrClockSkew.
	atMinus61, _ := NewSigner("skew-secret", WithClock(func() time.Time { return base.Add(-61 * time.Second) }))
	if err := atMinus61.Verify(http.MethodPost, "/api/internal/v1/vnc/consume", body, ts, nonce, sig); !errors.Is(err, ErrClockSkew) {
		t.Fatalf("expected ErrClockSkew at -61s, got %v", err)
	}
}

func TestSigner_NonceLengthAndTimestampDigitsValidation(t *testing.T) {
	t.Parallel()

	base := time.Unix(1735200000, 0).UTC()
	body := []byte(`{"ok":true}`)

	// Nonce shorter than 8 or longer than 128 must be rejected.
	for _, badNonce := range []string{"short", "1234567", strings.Repeat("a", 129)} {
		signer, _ := NewSigner(
			"nonce-test-secret",
			WithClock(func() time.Time { return base }),
			WithNonceGenerator(func() (string, error) { return badNonce, nil }),
		)
		ts, nonce, sig, err := signer.Sign(http.MethodPost, "/v1/egress/fetch", body)
		if err != nil {
			t.Fatalf("Sign(%q): %v", badNonce, err)
		}
		if err := signer.Verify(http.MethodPost, "/v1/egress/fetch", body, ts, nonce, sig); !errors.Is(err, ErrInvalidNonce) {
			t.Fatalf("Verify with nonce len=%d returned %v, want ErrInvalidNonce", len(badNonce), err)
		}
	}

	// Boundary nonce lengths 8 and 128 must succeed.
	for _, goodNonce := range []string{"12345678", strings.Repeat("b", 128)} {
		signer, _ := NewSigner(
			"nonce-test-secret",
			WithClock(func() time.Time { return base }),
			WithNonceGenerator(func() (string, error) { return goodNonce, nil }),
		)
		ts, nonce, sig, err := signer.Sign(http.MethodPost, "/v1/egress/fetch", body)
		if err != nil {
			t.Fatalf("Sign(%d): %v", len(goodNonce), err)
		}
		if err := signer.Verify(http.MethodPost, "/v1/egress/fetch", body, ts, nonce, sig); err != nil {
			t.Fatalf("Verify with valid nonce len=%d failed: %v", len(goodNonce), err)
		}
	}

	// Signed or non-digit timestamps must be rejected with ErrInvalidTimestamp.
	verifier, _ := NewSigner("nonce-test-secret", WithClock(func() time.Time { return base }))
	validNonce := "0123456789abcdef"
	for _, badTS := range []string{"+1735200000", "-1735200000", "1735200000a", "1735_200000"} {
		sig := hex.EncodeToString(verifier.computeMAC(http.MethodPost, "/v1/egress/fetch", badTS, validNonce, body))
		if err := verifier.Verify(http.MethodPost, "/v1/egress/fetch", body, badTS, validNonce, sig); !errors.Is(err, ErrInvalidTimestamp) {
			t.Fatalf("Verify with timestamp %q returned %v, want ErrInvalidTimestamp", badTS, err)
		}
	}
}

func TestCanonicalString_TrailingSlashAlignment(t *testing.T) {
	t.Parallel()

	body := []byte(`{"a":1}`)
	a := CanonicalString("POST", "/api/internal/v1/vnc/consume", "1735200000", "0123456789abcdef", body)
	b := CanonicalString("POST", "/api/internal/v1/vnc/consume/", "1735200000", "0123456789abcdef", body)
	c := CanonicalString("POST", "api/internal/v1/vnc/consume///", "1735200000", "0123456789abcdef", body)
	if a != b || a != c {
		t.Fatalf("trailing slash normalization mismatch:\na=%q\nb=%q\nc=%q", a, b, c)
	}

	rootA := CanonicalString("GET", "/", "1735200000", "0123456789abcdef", nil)
	rootB := CanonicalString("GET", "", "1735200000", "0123456789abcdef", nil)
	rootC := CanonicalString("GET", "///", "1735200000", "0123456789abcdef", nil)
	if rootA != rootB || rootA != rootC || !strings.Contains(rootA, "\n/\n") {
		t.Fatalf("root path normalization mismatch: %q %q %q", rootA, rootB, rootC)
	}

	// End-to-end Sign/Verify across trailing slash difference.
	base := time.Unix(1735200000, 0).UTC()
	signer, _ := NewSigner("slash-secret", WithClock(func() time.Time { return base }))
	ts, nonce, sig, err := signer.Sign(http.MethodPost, "/api/internal/v1/vnc/consume/", body)
	if err != nil {
		t.Fatalf("Sign: %v", err)
	}
	if err := signer.Verify(http.MethodPost, "/api/internal/v1/vnc/consume", body, ts, nonce, sig); err != nil {
		t.Fatalf("Verify without trailing slash failed: %v", err)
	}
}

func TestSigner_PrecheckRequest(t *testing.T) {
	t.Parallel()

	base := time.Unix(1735200000, 0).UTC()
	signer, err := NewSigner("precheck-test-secret", WithClock(func() time.Time { return base }))
	if err != nil {
		t.Fatalf("NewSigner: %v", err)
	}

	if err := signer.PrecheckRequest(nil); err == nil {
		t.Fatalf("expected error for nil request")
	}

	// Missing headers -> ErrMissingHeader.
	reqMissing := httptest.NewRequest(http.MethodPost, "http://127.0.0.1:8110/v1/egress/fetch", nil)
	if err := signer.PrecheckRequest(reqMissing); !errors.Is(err, ErrMissingHeader) {
		t.Fatalf("PrecheckRequest missing headers = %v, want ErrMissingHeader", err)
	}

	// Invalid nonce length -> ErrInvalidNonce.
	reqBadNonce := httptest.NewRequest(http.MethodPost, "http://127.0.0.1:8110/v1/egress/fetch", nil)
	reqBadNonce.Header.Set(HeaderTimestamp, "1735200000")
	reqBadNonce.Header.Set(HeaderNonce, "short")
	reqBadNonce.Header.Set(HeaderSignature, strings.Repeat("a", 64))
	if err := signer.PrecheckRequest(reqBadNonce); !errors.Is(err, ErrInvalidNonce) {
		t.Fatalf("PrecheckRequest bad nonce = %v, want ErrInvalidNonce", err)
	}

	// Invalid timestamp format -> ErrInvalidTimestamp.
	reqBadTS := httptest.NewRequest(http.MethodPost, "http://127.0.0.1:8110/v1/egress/fetch", nil)
	reqBadTS.Header.Set(HeaderTimestamp, "+1735200000")
	reqBadTS.Header.Set(HeaderNonce, "0123456789abcdef")
	reqBadTS.Header.Set(HeaderSignature, strings.Repeat("a", 64))
	if err := signer.PrecheckRequest(reqBadTS); !errors.Is(err, ErrInvalidTimestamp) {
		t.Fatalf("PrecheckRequest bad timestamp = %v, want ErrInvalidTimestamp", err)
	}

	// Timestamp outside clock skew -> ErrClockSkew.
	reqSkew := httptest.NewRequest(http.MethodPost, "http://127.0.0.1:8110/v1/egress/fetch", nil)
	reqSkew.Header.Set(HeaderTimestamp, "1735199900") // -100s
	reqSkew.Header.Set(HeaderNonce, "0123456789abcdef")
	reqSkew.Header.Set(HeaderSignature, strings.Repeat("a", 64))
	if err := signer.PrecheckRequest(reqSkew); !errors.Is(err, ErrClockSkew) {
		t.Fatalf("PrecheckRequest skewed timestamp = %v, want ErrClockSkew", err)
	}

	// Non-64-char or non-hex signature -> ErrInvalidSignature.
	for _, badSig := range []string{"abcd", strings.Repeat("a", 63), strings.Repeat("a", 65), strings.Repeat("z", 64)} {
		reqBadSig := httptest.NewRequest(http.MethodPost, "http://127.0.0.1:8110/v1/egress/fetch", nil)
		reqBadSig.Header.Set(HeaderTimestamp, "1735200000")
		reqBadSig.Header.Set(HeaderNonce, "0123456789abcdef")
		reqBadSig.Header.Set(HeaderSignature, badSig)
		if err := signer.PrecheckRequest(reqBadSig); !errors.Is(err, ErrInvalidSignature) {
			t.Fatalf("PrecheckRequest bad signature %q = %v, want ErrInvalidSignature", badSig, err)
		}
	}

	// Missing X-TuraIDC-Body-SHA256 -> ErrMissingHeader.
	reqNoBodyHash := httptest.NewRequest(http.MethodPost, "http://127.0.0.1:8110/v1/egress/fetch", nil)
	reqNoBodyHash.Header.Set(HeaderTimestamp, "1735200030")
	reqNoBodyHash.Header.Set(HeaderNonce, "0123456789abcdef")
	reqNoBodyHash.Header.Set(HeaderSignature, strings.Repeat("ab", 32))
	if err := signer.PrecheckRequest(reqNoBodyHash); !errors.Is(err, ErrMissingHeader) {
		t.Fatalf("PrecheckRequest missing body hash = %v, want ErrMissingHeader", err)
	}

	// Forged 64-char hex signature with valid timestamp/nonce/body-hash MUST be rejected at precheck.
	reqForgedSig := httptest.NewRequest(http.MethodPost, "http://127.0.0.1:8110/v1/egress/fetch", nil)
	reqForgedSig.Header.Set(HeaderTimestamp, "1735200030")
	reqForgedSig.Header.Set(HeaderNonce, "0123456789abcdef")
	reqForgedSig.Header.Set(HeaderBodySHA256, strings.Repeat("0", 64))
	reqForgedSig.Header.Set(HeaderSignature, strings.Repeat("0", 64))
	if err := signer.PrecheckRequest(reqForgedSig); !errors.Is(err, ErrInvalidSignature) {
		t.Fatalf("PrecheckRequest forged signature = %v, want ErrInvalidSignature", err)
	}

	// Genuinely signed request passes PrecheckRequest without needing r.Body to be read.
	reqOK := httptest.NewRequest(http.MethodPost, "http://127.0.0.1:8110/v1/egress/fetch", nil)
	if err := signer.SignRequest(reqOK, []byte(`{"url":"https://example.com"}`)); err != nil {
		t.Fatalf("SignRequest: %v", err)
	}
	if err := signer.PrecheckRequest(reqOK); err != nil {
		t.Fatalf("PrecheckRequest valid signed headers failed: %v", err)
	}
}
