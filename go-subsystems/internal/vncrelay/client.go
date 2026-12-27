package vncrelay

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"strconv"
	"strings"
	"time"

	"github.com/caokai674/TuraIDC/go-subsystems/pkg/internalauth"
)

const (
	consumeEndpoint = "/api/internal/v1/vnc/consume"
	refreshEndpoint = "/api/internal/v1/vnc/refresh"
	maxAPIRespBytes = 64 * 1024
)

var (
	ErrOriginForbidden = errors.New("vncrelay: client origin forbidden")
	ErrTokenGone       = errors.New("vncrelay: token not found or expired")
	ErrTokenInvalid    = errors.New("vncrelay: token invalid")
	ErrInternalAPI     = errors.New("vncrelay: internal control-plane API failure")
)

// FlexBool parses JSON booleans, integers, or strings ("1", "true", "0", "false").
type FlexBool bool

func (b *FlexBool) UnmarshalJSON(data []byte) error {
	trimmed := strings.TrimSpace(string(data))
	if trimmed == "" || trimmed == "null" {
		*b = false
		return nil
	}
	if strings.HasPrefix(trimmed, "\"") {
		var s string
		if err := json.Unmarshal(data, &s); err != nil {
			return err
		}
		s = strings.ToLower(strings.TrimSpace(s))
		*b = s == "1" || s == "true"
		return nil
	}
	var bv bool
	if err := json.Unmarshal(data, &bv); err == nil {
		*b = FlexBool(bv)
		return nil
	}
	var iv int64
	if err := json.Unmarshal(data, &iv); err == nil {
		*b = iv != 0
		return nil
	}
	return fmt.Errorf("cannot unmarshal %s into FlexBool", trimmed)
}

// FlexInt parses JSON numbers or numeric strings.
type FlexInt int

func (n *FlexInt) UnmarshalJSON(data []byte) error {
	trimmed := strings.TrimSpace(string(data))
	if trimmed == "" || trimmed == "null" {
		*n = 0
		return nil
	}
	if strings.HasPrefix(trimmed, "\"") {
		var s string
		if err := json.Unmarshal(data, &s); err != nil {
			return err
		}
		s = strings.TrimSpace(s)
		if s == "" {
			*n = 0
			return nil
		}
		v, err := strconv.Atoi(s)
		if err != nil {
			return err
		}
		*n = FlexInt(v)
		return nil
	}
	var v int
	if err := json.Unmarshal(data, &v); err != nil {
		return err
	}
	*n = FlexInt(v)
	return nil
}

// FlexInt64 parses JSON int64 values or numeric strings.
type FlexInt64 int64

func (n *FlexInt64) UnmarshalJSON(data []byte) error {
	trimmed := strings.TrimSpace(string(data))
	if trimmed == "" || trimmed == "null" {
		*n = 0
		return nil
	}
	if strings.HasPrefix(trimmed, "\"") {
		var s string
		if err := json.Unmarshal(data, &s); err != nil {
			return err
		}
		s = strings.TrimSpace(s)
		if s == "" {
			*n = 0
			return nil
		}
		v, err := strconv.ParseInt(s, 10, 64)
		if err != nil {
			return err
		}
		*n = FlexInt64(v)
		return nil
	}
	var v int64
	if err := json.Unmarshal(data, &v); err != nil {
		return err
	}
	*n = FlexInt64(v)
	return nil
}

// UpstreamParams represents the upstream VNC target returned by Laravel's internal API.
type UpstreamParams struct {
	Host          string          `json:"host"`
	Port          FlexInt         `json:"port"`
	Path          string          `json:"path"`
	Encrypt       FlexBool        `json:"encrypt"`
	Origin        string          `json:"origin,omitempty"`
	ServiceID     FlexInt64       `json:"service_id,omitempty"`
	AllowedOrigin string          `json:"allowed_origin,omitempty"`
	Raw           json.RawMessage `json:"-"`
}

// SameTarget reports whether two UpstreamParams point to the exact same upstream WebSocket target.
func (p *UpstreamParams) SameTarget(other *UpstreamParams) bool {
	if p == nil || other == nil {
		return p == other
	}
	return strings.TrimSpace(p.Host) == strings.TrimSpace(other.Host) &&
		int(p.Port) == int(other.Port) &&
		strings.TrimSpace(p.Path) == strings.TrimSpace(other.Path) &&
		bool(p.Encrypt) == bool(other.Encrypt) &&
		strings.TrimSpace(p.Origin) == strings.TrimSpace(other.Origin)
}

type apiEnvelope struct {
	Code    int             `json:"code"`
	Message string          `json:"message,omitempty"`
	Data    json.RawMessage `json:"data"`
}

// InternalClient calls Laravel's HMAC-signed internal VNC control-plane endpoints.
type InternalClient struct {
	baseURL    string
	hostHeader string
	signer     *internalauth.Signer
	httpClient *http.Client
}

// NewInternalClient creates an InternalClient; fails closed if secret is empty.
func NewInternalClient(baseURL, secret string, timeout time.Duration) (*InternalClient, error) {
	signer, err := internalauth.NewSigner(secret)
	if err != nil {
		return nil, err
	}
	if timeout <= 0 {
		timeout = DefaultHandshakeTimeout
	}
	return &InternalClient{
		baseURL: strings.TrimRight(strings.TrimSpace(baseURL), "/"),
		signer:  signer,
		httpClient: &http.Client{
			Timeout: timeout,
			Transport: &http.Transport{
				Proxy:               nil, // Loopback internal API must not traverse external HTTP proxies.
				MaxIdleConns:        64,
				MaxIdleConnsPerHost: 64,
				IdleConnTimeout:     60 * time.Second,
			},
			CheckRedirect: func(_ *http.Request, _ []*http.Request) error {
				return http.ErrUseLastResponse
			},
		},
	}, nil
}

// SetHostHeader sets an optional HTTP Host header override for internal API requests
// (useful when connecting to internal Nginx on loopback such as http://127.0.0.1:8080).
func (c *InternalClient) SetHostHeader(host string) {
	if c != nil {
		c.hostHeader = strings.TrimSpace(host)
	}
}

// CloseIdleConnections releases idle keep-alive connections held by the internal API client.
func (c *InternalClient) CloseIdleConnections() {
	if c != nil && c.httpClient != nil {
		c.httpClient.CloseIdleConnections()
	}
}

// Consume exchanges a single-use relay token and client Origin for upstream VNC params.
func (c *InternalClient) Consume(ctx context.Context, token, origin string) (*UpstreamParams, error) {
	payload, err := json.Marshal(struct {
		Token  string `json:"token"`
		Origin string `json:"origin"`
	}{
		Token:  token,
		Origin: origin,
	})
	if err != nil {
		return nil, fmt.Errorf("%w: marshal consume request: %w", ErrInternalAPI, err)
	}

	status, body, err := c.doSignedPost(ctx, consumeEndpoint, payload)
	if err != nil {
		return nil, fmt.Errorf("%w: %w", ErrInternalAPI, err)
	}

	switch status {
	case http.StatusOK:
		return decodeUpstreamParams(body)
	case http.StatusForbidden:
		return nil, ErrOriginForbidden
	case http.StatusNotFound, http.StatusGone:
		return nil, ErrTokenGone
	case http.StatusUnprocessableEntity, http.StatusBadRequest:
		return nil, ErrTokenInvalid
	default:
		return nil, fmt.Errorf("%w: consume returned status %d", ErrInternalAPI, status)
	}
}

// Refresh asks Laravel to re-acquire fresh upstream VNC connection params once.
func (c *InternalClient) Refresh(ctx context.Context, current *UpstreamParams) (*UpstreamParams, error) {
	if current == nil {
		return nil, fmt.Errorf("%w: nil current params", ErrInternalAPI)
	}

	rawParams := current.Raw
	if len(bytes.TrimSpace(rawParams)) == 0 {
		var err error
		rawParams, err = json.Marshal(current)
		if err != nil {
			return nil, fmt.Errorf("%w: marshal refresh params: %w", ErrInternalAPI, err)
		}
	}

	payload, err := json.Marshal(struct {
		Params json.RawMessage `json:"params"`
	}{
		Params: rawParams,
	})
	if err != nil {
		return nil, fmt.Errorf("%w: marshal refresh request: %w", ErrInternalAPI, err)
	}

	status, body, err := c.doSignedPost(ctx, refreshEndpoint, payload)
	if err != nil {
		return nil, fmt.Errorf("%w: %w", ErrInternalAPI, err)
	}
	if status != http.StatusOK {
		return nil, fmt.Errorf("%w: refresh returned status %d", ErrInternalAPI, status)
	}
	return decodeUpstreamParams(body)
}

func (c *InternalClient) doSignedPost(ctx context.Context, endpoint string, body []byte) (int, []byte, error) {
	req, err := http.NewRequestWithContext(ctx, http.MethodPost, c.baseURL+endpoint, bytes.NewReader(body))
	if err != nil {
		return 0, nil, err
	}
	if c.hostHeader != "" {
		req.Host = c.hostHeader
	}
	req.Header.Set("Content-Type", "application/json")
	req.Header.Set("Accept", "application/json")
	if err := c.signer.SignRequest(req, body); err != nil {
		return 0, nil, err
	}

	resp, err := c.httpClient.Do(req)
	if err != nil {
		return 0, nil, err
	}
	defer func() { _ = resp.Body.Close() }()

	respBody, err := io.ReadAll(io.LimitReader(resp.Body, maxAPIRespBytes))
	if err != nil {
		return resp.StatusCode, nil, err
	}
	return resp.StatusCode, respBody, nil
}

func decodeUpstreamParams(body []byte) (*UpstreamParams, error) {
	var env apiEnvelope
	if err := json.Unmarshal(body, &env); err != nil {
		return nil, fmt.Errorf("%w: invalid response JSON: %w", ErrInternalAPI, err)
	}
	if env.Code != 0 {
		return nil, fmt.Errorf("%w: API code %d", ErrInternalAPI, env.Code)
	}
	trimmedData := bytes.TrimSpace(env.Data)
	if len(trimmedData) == 0 || bytes.Equal(trimmedData, []byte("null")) {
		return nil, fmt.Errorf("%w: empty data payload", ErrInternalAPI)
	}

	var params UpstreamParams
	if err := json.Unmarshal(trimmedData, &params); err != nil {
		return nil, fmt.Errorf("%w: invalid upstream params: %w", ErrInternalAPI, err)
	}
	params.Raw = append(json.RawMessage(nil), trimmedData...)

	if strings.TrimSpace(params.Host) == "" || int(params.Port) <= 0 || int(params.Port) > 65535 {
		return nil, fmt.Errorf("%w: upstream host/port invalid", ErrInternalAPI)
	}
	return &params, nil
}
