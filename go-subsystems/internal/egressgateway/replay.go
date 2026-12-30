package egressgateway

import (
	"sync"
	"time"
)

const defaultMaxNonceEntries = 100000

// NonceStore tracks recently accepted HMAC nonces in process-local memory to
// prevent replay attacks within the timestamp skew window (±60s), with periodic
// TTL eviction.
//
// Deployment constraint: because state is held in-process, egress-gateway must
// run as a single loopback instance per backend host. Multi-replica deployments
// must replace this store with a shared backend (e.g. Redis SET NX EX).
type NonceStore struct {
	mu      sync.Mutex
	entries map[string]time.Time
	ttl     time.Duration
	maxSize int
	now     func() time.Time

	stopOnce sync.Once
	stopCh   chan struct{}
}

// NewNonceStore creates a NonceStore with the given TTL and starts a periodic
// cleanup goroutine. Call Close when done to stop the cleanup goroutine.
func NewNonceStore(ttl time.Duration, now func() time.Time) *NonceStore {
	if ttl <= 0 {
		ttl = DefaultNonceTTL
	}
	if now == nil {
		now = time.Now
	}
	ns := &NonceStore{
		entries: make(map[string]time.Time, 256),
		ttl:     ttl,
		maxSize: defaultMaxNonceEntries,
		now:     now,
		stopCh:  make(chan struct{}),
	}

	cleanupInterval := ttl / 2
	if cleanupInterval < time.Second {
		cleanupInterval = time.Second
	}
	if cleanupInterval > time.Minute {
		cleanupInterval = time.Minute
	}
	go ns.cleanupLoop(cleanupInterval)
	return ns
}

// CheckAndMark atomically checks whether nonce has already been seen (and not
// expired). If unseen, it records the nonce with expiry = now + ttl and returns
// true. If already seen and unexpired (or empty), it returns false.
func (s *NonceStore) CheckAndMark(nonce string) bool {
	if nonce == "" {
		return false
	}
	now := s.now()

	s.mu.Lock()
	defer s.mu.Unlock()

	if exp, exists := s.entries[nonce]; exists && now.Before(exp) {
		return false
	}
	if len(s.entries) >= s.maxSize {
		s.evictExpiredLocked(now)
		// If still at capacity after purging expired entries, reject to stay bounded.
		if len(s.entries) >= s.maxSize {
			return false
		}
	}
	s.entries[nonce] = now.Add(s.ttl)
	return true
}

// Purge removes all expired nonce entries immediately.
func (s *NonceStore) Purge() int {
	s.mu.Lock()
	defer s.mu.Unlock()
	return s.evictExpiredLocked(s.now())
}

// Size returns the current number of stored nonces (for observability/tests).
func (s *NonceStore) Size() int {
	s.mu.Lock()
	defer s.mu.Unlock()
	return len(s.entries)
}

// Close stops the background cleanup goroutine.
func (s *NonceStore) Close() {
	s.stopOnce.Do(func() {
		close(s.stopCh)
	})
}

func (s *NonceStore) evictExpiredLocked(now time.Time) int {
	removed := 0
	for k, exp := range s.entries {
		if !now.Before(exp) {
			delete(s.entries, k)
			removed++
		}
	}
	return removed
}

func (s *NonceStore) cleanupLoop(interval time.Duration) {
	ticker := time.NewTicker(interval)
	defer ticker.Stop()
	for {
		select {
		case <-ticker.C:
			s.Purge()
		case <-s.stopCh:
			return
		}
	}
}
