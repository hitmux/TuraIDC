package internalauth

import (
	"crypto/hmac"
	"crypto/rand"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"net/http"
	"strconv"
	"strings"
	"time"
)

const (
	HeaderTimestamp  = "X-TuraIDC-Timestamp"
	HeaderNonce      = "X-TuraIDC-Nonce"
	HeaderSignature  = "X-TuraIDC-Signature"
	HeaderBodySHA256 = "X-TuraIDC-Body-SHA256"

	DefaultMaxSkew = 60 * time.Second
	MinNonceLength = 8
	MaxNonceLength = 128
	nonceByteLen   = 16
)

var (
	ErrEmptySecret      = errors.New("internalauth: shared secret must not be empty")
	ErrMissingHeader    = errors.New("internalauth: missing required authentication header")
	ErrInvalidTimestamp = errors.New("internalauth: invalid timestamp header")
	ErrInvalidNonce     = errors.New("internalauth: invalid nonce header")
	ErrInvalidBodyHash  = errors.New("internalauth: invalid body hash header")
	ErrClockSkew        = errors.New("internalauth: timestamp outside allowed clock skew window")
	ErrInvalidSignature = errors.New("internalauth: invalid signature")
)

// Option customizes a Signer.
type Option func(*Signer)

// WithMaxSkew sets the maximum allowed clock skew window for Verify.
func WithMaxSkew(d time.Duration) Option {
	return func(s *Signer) {
		if d > 0 {
			s.maxSkew = d
		}
	}
}

// WithClock overrides the time source (intended for tests).
func WithClock(now func() time.Time) Option {
	return func(s *Signer) {
		if now != nil {
			s.now = now
		}
	}
}

// WithNonceGenerator overrides nonce generation (intended for tests).
func WithNonceGenerator(gen func() (string, error)) Option {
	return func(s *Signer) {
		if gen != nil {
			s.nonceGen = gen
		}
	}
}

// Signer signs and verifies internal PHP <-> Go HTTP requests using HMAC-SHA256.
type Signer struct {
	secret   []byte
	maxSkew  time.Duration
	now      func() time.Time
	nonceGen func() (string, error)
}

// NewSigner constructs a Signer and fails closed when secret is empty or whitespace.
func NewSigner(secret string, opts ...Option) (*Signer, error) {
	normalized := strings.TrimSpace(secret)
	if normalized == "" {
		return nil, ErrEmptySecret
	}
	s := &Signer{
		secret:   []byte(normalized),
		maxSkew:  DefaultMaxSkew,
		now:      time.Now,
		nonceGen: defaultNonce,
	}
	for _, opt := range opts {
		if opt != nil {
			opt(s)
		}
	}
	return s, nil
}

func defaultNonce() (string, error) {
	var buf [nonceByteLen]byte
	if _, err := rand.Read(buf[:]); err != nil {
		return "", fmt.Errorf("internalauth: generate nonce: %w", err)
	}
	return hex.EncodeToString(buf[:]), nil
}

// CanonicalStringWithBodyHash builds the exact HMAC payload using a precomputed lowercase hex SHA-256 body digest:
// METHOD + "\n" + PATH + "\n" + TIMESTAMP + "\n" + NONCE + "\n" + BODY_SHA256_HEX.
// Non-root paths have trailing slashes stripped to align with Laravel $request->path().
func CanonicalStringWithBodyHash(method, path, timestamp, nonce, bodyHashHex string) string {
	trimmedPath := strings.Trim(strings.TrimSpace(path), "/")
	normalizedPath := "/"
	if trimmedPath != "" {
		normalizedPath = "/" + trimmedPath
	}
	return strings.ToUpper(strings.TrimSpace(method)) + "\n" +
		normalizedPath + "\n" +
		strings.TrimSpace(timestamp) + "\n" +
		strings.TrimSpace(nonce) + "\n" +
		strings.ToLower(strings.TrimSpace(bodyHashHex))
}

// CanonicalString builds the exact HMAC payload:
// METHOD + "\n" + PATH + "\n" + TIMESTAMP + "\n" + NONCE + "\n" + SHA256_HEX(BODY).
// Non-root paths have trailing slashes stripped to align with Laravel $request->path().
func CanonicalString(method, path, timestamp, nonce string, body []byte) string {
	bodySum := sha256.Sum256(body)
	return CanonicalStringWithBodyHash(method, path, timestamp, nonce, hex.EncodeToString(bodySum[:]))
}

func (s *Signer) computeMACWithBodyHash(method, path, timestamp, nonce, bodyHashHex string) []byte {
	mac := hmac.New(sha256.New, s.secret)
	_, _ = mac.Write([]byte(CanonicalStringWithBodyHash(method, path, timestamp, nonce, bodyHashHex)))
	return mac.Sum(nil)
}

func (s *Signer) computeMAC(method, path, timestamp, nonce string, body []byte) []byte {
	bodySum := sha256.Sum256(body)
	return s.computeMACWithBodyHash(method, path, timestamp, nonce, hex.EncodeToString(bodySum[:]))
}

// Sign generates timestamp, nonce, and hex-encoded HMAC-SHA256 signature.
func (s *Signer) Sign(method, path string, body []byte) (timestamp, nonce, signature string, err error) {
	if len(s.secret) == 0 {
		return "", "", "", ErrEmptySecret
	}
	nonce, err = s.nonceGen()
	if err != nil {
		return "", "", "", err
	}
	timestamp = strconv.FormatInt(s.now().UTC().Unix(), 10)
	signature = hex.EncodeToString(s.computeMAC(method, path, timestamp, nonce, body))
	return timestamp, nonce, signature, nil
}

// SignRequest attaches X-TuraIDC-Timestamp, X-TuraIDC-Nonce, X-TuraIDC-Body-SHA256, and X-TuraIDC-Signature to req.
func (s *Signer) SignRequest(req *http.Request, body []byte) error {
	if req == nil || req.URL == nil {
		return errors.New("internalauth: nil request or URL")
	}
	ts, nonce, sig, err := s.Sign(req.Method, req.URL.Path, body)
	if err != nil {
		return err
	}
	bodySum := sha256.Sum256(body)
	req.Header.Set(HeaderTimestamp, ts)
	req.Header.Set(HeaderNonce, nonce)
	req.Header.Set(HeaderBodySHA256, hex.EncodeToString(bodySum[:]))
	req.Header.Set(HeaderSignature, sig)
	return nil
}

// PrecheckRequest validates internal authentication headers AND proves shared-secret possession
// in constant time against X-TuraIDC-Body-SHA256 before reading a single byte of r.Body.
// Unauthenticated callers (even with syntactically valid headers) are rejected at 0 body bytes.
func (s *Signer) PrecheckRequest(req *http.Request) error {
	if req == nil || req.URL == nil {
		return errors.New("internalauth: nil request or URL")
	}
	ts := req.Header.Get(HeaderTimestamp)
	nonce := req.Header.Get(HeaderNonce)
	sig := req.Header.Get(HeaderSignature)
	gotMAC, err := s.precheckHeaders(ts, nonce, sig)
	if err != nil {
		return err
	}

	bodyHashHex, err := validateHexDigest(req.Header.Get(HeaderBodySHA256))
	if err != nil {
		return err
	}

	expectedMAC := s.computeMACWithBodyHash(req.Method, req.URL.Path, ts, nonce, bodyHashHex)
	if !hmac.Equal(gotMAC, expectedMAC) {
		return ErrInvalidSignature
	}
	return nil
}

func validateHexDigest(raw string) (string, error) {
	trimmed := strings.ToLower(strings.TrimSpace(raw))
	if trimmed == "" {
		return "", ErrMissingHeader
	}
	if len(trimmed) != hex.EncodedLen(sha256.Size) {
		return "", ErrInvalidBodyHash
	}
	decoded, err := hex.DecodeString(trimmed)
	if err != nil || len(decoded) != sha256.Size {
		return "", ErrInvalidBodyHash
	}
	return trimmed, nil
}

func (s *Signer) precheckHeaders(timestamp, nonce, signature string) ([]byte, error) {
	if len(s.secret) == 0 {
		return nil, ErrEmptySecret
	}
	timestamp = strings.TrimSpace(timestamp)
	nonce = strings.TrimSpace(nonce)
	signature = strings.TrimSpace(signature)
	if timestamp == "" || nonce == "" || signature == "" {
		return nil, ErrMissingHeader
	}
	if len(nonce) < MinNonceLength || len(nonce) > MaxNonceLength {
		return nil, ErrInvalidNonce
	}
	if !isASCIIDigits(timestamp) {
		return nil, ErrInvalidTimestamp
	}

	unixSec, err := strconv.ParseInt(timestamp, 10, 64)
	if err != nil {
		return nil, ErrInvalidTimestamp
	}

	delta := s.now().UTC().Sub(time.Unix(unixSec, 0).UTC())
	if delta < 0 {
		delta = -delta
	}
	if delta > s.maxSkew {
		return nil, ErrClockSkew
	}

	if len(signature) != hex.EncodedLen(sha256.Size) {
		return nil, ErrInvalidSignature
	}
	gotMAC, err := hex.DecodeString(signature)
	if err != nil || len(gotMAC) != sha256.Size {
		return nil, ErrInvalidSignature
	}
	return gotMAC, nil
}

// Verify checks timestamp freshness and validates the HMAC-SHA256 signature in constant time.
func (s *Signer) Verify(method, path string, body []byte, timestamp, nonce, signature string) error {
	gotMAC, err := s.precheckHeaders(timestamp, nonce, signature)
	if err != nil {
		return err
	}

	expectedMAC := s.computeMAC(
		method,
		path,
		strings.TrimSpace(timestamp),
		strings.TrimSpace(nonce),
		body,
	)
	if !hmac.Equal(gotMAC, expectedMAC) {
		return ErrInvalidSignature
	}
	return nil
}

// VerifyRequest extracts the internal auth headers from req and verifies them against body.
// If X-TuraIDC-Body-SHA256 is present, it must also match SHA-256(body) in constant time.
func (s *Signer) VerifyRequest(req *http.Request, body []byte) error {
	if req == nil || req.URL == nil {
		return errors.New("internalauth: nil request or URL")
	}
	if rawHash := strings.TrimSpace(req.Header.Get(HeaderBodySHA256)); rawHash != "" {
		headerHash, err := validateHexDigest(rawHash)
		if err != nil {
			return err
		}
		actualSum := sha256.Sum256(body)
		actualHash := hex.EncodeToString(actualSum[:])
		if !hmac.Equal([]byte(headerHash), []byte(actualHash)) {
			return ErrInvalidSignature
		}
	}
	return s.Verify(
		req.Method,
		req.URL.Path,
		body,
		req.Header.Get(HeaderTimestamp),
		req.Header.Get(HeaderNonce),
		req.Header.Get(HeaderSignature),
	)
}

func isASCIIDigits(s string) bool {
	if s == "" {
		return false
	}
	for i := 0; i < len(s); i++ {
		if s[i] < '0' || s[i] > '9' {
			return false
		}
	}
	return true
}
