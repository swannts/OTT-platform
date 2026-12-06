package storage

import (
	"context"
	"crypto/hmac"
	"crypto/md5"
	"crypto/sha256"
	"encoding/base64"
	"encoding/hex"
	"encoding/xml"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"mime"
	"net/http"
	"net/url"
	"os"
	"path/filepath"
	"sort"
	"strconv"
	"strings"
	"time"
)

const emptyPayloadSHA256 = "e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855"

type s3ErrorResponse struct {
	Code    string `xml:"Code"`
	Message string `xml:"Message"`
}

// S3Client provides AWS SigV4 S3/R2 object operations using the Go standard library.
type S3Client struct {
	Endpoint     string
	Region       string
	Bucket       string
	AccessKey    string
	SecretKey    string
	UsePathStyle bool
	HTTPClient   *http.Client
}

// NewS3Client constructs an S3/R2 client with safe defaults.
func NewS3Client(endpoint, region, bucket, accessKey, secretKey string, usePathStyle bool) *S3Client {
	trimmedRegion := strings.TrimSpace(region)
	if trimmedRegion == "" {
		trimmedRegion = "us-east-1"
	}
	return &S3Client{
		Endpoint:     strings.TrimSpace(endpoint),
		Region:       trimmedRegion,
		Bucket:       strings.TrimSpace(bucket),
		AccessKey:    strings.TrimSpace(accessKey),
		SecretKey:    strings.TrimSpace(secretKey),
		UsePathStyle: usePathStyle,
		HTTPClient: &http.Client{
			Timeout: 30 * time.Minute,
		},
	}
}

// Configured reports whether the client has the minimum required credentials and bucket.
func (c *S3Client) Configured() bool {
	return c != nil && c.Bucket != "" && c.AccessKey != "" && c.SecretKey != ""
}

// GetObject downloads a remote S3/R2 object to destPath.
func (c *S3Client) GetObject(ctx context.Context, key, destPath string) error {
	if !c.Configured() {
		return errors.New("s3 client is not configured")
	}
	if err := os.MkdirAll(filepath.Dir(destPath), 0750); err != nil {
		return fmt.Errorf("create destination directory: %w", err)
	}

	req, err := c.newSignedRequest(ctx, http.MethodGet, key, nil, 0, emptyPayloadSHA256, nil)
	if err != nil {
		return err
	}
	resp, err := c.httpClient().Do(req)
	if err != nil {
		return fmt.Errorf("s3 get object %q: %w", key, err)
	}
	defer resp.Body.Close()

	if resp.StatusCode != http.StatusOK {
		return parseS3Error("get object", key, resp)
	}

	tmpPath := destPath + ".part"
	out, err := os.OpenFile(tmpPath, os.O_CREATE|os.O_WRONLY|os.O_TRUNC, 0640)
	if err != nil {
		return fmt.Errorf("open destination file: %w", err)
	}
	if _, err := io.Copy(out, resp.Body); err != nil {
		_ = out.Close()
		_ = os.Remove(tmpPath)
		return fmt.Errorf("write destination file: %w", err)
	}
	if err := out.Close(); err != nil {
		_ = os.Remove(tmpPath)
		return fmt.Errorf("close destination file: %w", err)
	}
	if err := os.Rename(tmpPath, destPath); err != nil {
		_ = os.Remove(tmpPath)
		return fmt.Errorf("finalize destination file: %w", err)
	}
	return nil
}

// PutObject uploads srcPath to the remote S3/R2 key with Content-Type, Content-MD5, and x-amz-content-sha256.
func (c *S3Client) PutObject(ctx context.Context, key, srcPath string) error {
	if !c.Configured() {
		return errors.New("s3 client is not configured")
	}

	file, err := os.Open(srcPath)
	if err != nil {
		return fmt.Errorf("open source file %q: %w", srcPath, err)
	}
	defer file.Close()

	info, err := file.Stat()
	if err != nil {
		return fmt.Errorf("stat source file %q: %w", srcPath, err)
	}
	if !info.Mode().IsRegular() {
		return fmt.Errorf("source path %q is not a regular file", srcPath)
	}

	shaHash := sha256.New()
	md5Hash := md5.New()
	if _, err := io.Copy(io.MultiWriter(shaHash, md5Hash), file); err != nil {
		return fmt.Errorf("hash source file %q: %w", srcPath, err)
	}
	if _, err := file.Seek(0, io.SeekStart); err != nil {
		return fmt.Errorf("rewind source file %q: %w", srcPath, err)
	}

	payloadSHA256 := hex.EncodeToString(shaHash.Sum(nil))
	contentMD5 := base64.StdEncoding.EncodeToString(md5Hash.Sum(nil))
	extraHeaders := map[string]string{
		"content-type": contentTypeForPath(srcPath),
		"content-md5":  contentMD5,
	}

	req, err := c.newSignedRequest(ctx, http.MethodPut, key, file, info.Size(), payloadSHA256, extraHeaders)
	if err != nil {
		return err
	}
	resp, err := c.httpClient().Do(req)
	if err != nil {
		return fmt.Errorf("s3 put object %q: %w", key, err)
	}
	defer resp.Body.Close()

	if resp.StatusCode < 200 || resp.StatusCode >= 300 {
		return parseS3Error("put object", key, resp)
	}
	return nil
}

// HeadObject verifies an object exists and returns its Content-Length.
func (c *S3Client) HeadObject(ctx context.Context, key string) (int64, error) {
	if !c.Configured() {
		return 0, errors.New("s3 client is not configured")
	}

	req, err := c.newSignedRequest(ctx, http.MethodHead, key, nil, 0, emptyPayloadSHA256, nil)
	if err != nil {
		return 0, err
	}
	resp, err := c.httpClient().Do(req)
	if err != nil {
		return 0, fmt.Errorf("s3 head object %q: %w", key, err)
	}
	defer resp.Body.Close()

	if resp.StatusCode != http.StatusOK {
		return 0, parseS3Error("head object", key, resp)
	}
	if resp.ContentLength >= 0 {
		return resp.ContentLength, nil
	}
	if rawLen := resp.Header.Get("Content-Length"); rawLen != "" {
		parsed, err := strconv.ParseInt(rawLen, 10, 64)
		if err == nil {
			return parsed, nil
		}
	}
	return 0, nil
}

// UploadDirectory recursively uploads all regular files in localDir under remotePrefix.
func (c *S3Client) UploadDirectory(ctx context.Context, localDir, remotePrefix string) error {
	if !c.Configured() {
		return errors.New("s3 client is not configured")
	}
	prefix := strings.Trim(filepath.ToSlash(remotePrefix), "/")
	return filepath.WalkDir(localDir, func(path string, entry fs.DirEntry, walkErr error) error {
		if walkErr != nil {
			return walkErr
		}
		if ctx.Err() != nil {
			return ctx.Err()
		}
		if entry.IsDir() || !entry.Type().IsRegular() {
			return nil
		}
		rel, err := filepath.Rel(localDir, path)
		if err != nil {
			return err
		}
		remoteKey := filepath.ToSlash(rel)
		if prefix != "" {
			remoteKey = prefix + "/" + remoteKey
		}
		return c.PutObject(ctx, remoteKey, path)
	})
}

func (c *S3Client) httpClient() *http.Client {
	if c.HTTPClient != nil {
		return c.HTTPClient
	}
	return http.DefaultClient
}

func (c *S3Client) buildEndpoint(key string) (scheme, host, canonicalURI, rawURL string, err error) {
	cleanKey := strings.TrimLeft(filepath.ToSlash(key), "/")
	escapedKey := escapeS3Path(cleanKey)
	escapedBucket := awsURIEscape(c.Bucket)

	if c.Endpoint == "" {
		scheme = "https"
		if c.UsePathStyle {
			host = fmt.Sprintf("s3.%s.amazonaws.com", c.Region)
			canonicalURI = "/" + escapedBucket + "/" + escapedKey
		} else {
			host = fmt.Sprintf("%s.s3.%s.amazonaws.com", c.Bucket, c.Region)
			canonicalURI = "/" + escapedKey
		}
		rawURL = fmt.Sprintf("%s://%s%s", scheme, host, canonicalURI)
		return scheme, host, canonicalURI, rawURL, nil
	}

	rawEndpoint := c.Endpoint
	if !strings.Contains(rawEndpoint, "://") {
		rawEndpoint = "https://" + rawEndpoint
	}
	parsed, err := url.Parse(rawEndpoint)
	if err != nil || parsed.Host == "" {
		return "", "", "", "", fmt.Errorf("invalid S3 endpoint %q", c.Endpoint)
	}
	scheme = parsed.Scheme
	basePath := strings.TrimRight(parsed.EscapedPath(), "/")
	if c.UsePathStyle {
		host = parsed.Host
		canonicalURI = basePath + "/" + escapedBucket + "/" + escapedKey
	} else {
		host = c.Bucket + "." + parsed.Host
		canonicalURI = basePath + "/" + escapedKey
	}
	rawURL = fmt.Sprintf("%s://%s%s", scheme, host, canonicalURI)
	return scheme, host, canonicalURI, rawURL, nil
}

func (c *S3Client) newSignedRequest(
	ctx context.Context,
	method string,
	key string,
	body io.Reader,
	contentLength int64,
	payloadSHA256 string,
	extraHeaders map[string]string,
) (*http.Request, error) {
	_, host, canonicalURI, rawURL, err := c.buildEndpoint(key)
	if err != nil {
		return nil, err
	}

	req, err := http.NewRequestWithContext(ctx, method, rawURL, body)
	if err != nil {
		return nil, fmt.Errorf("create request: %w", err)
	}
	req.Host = host
	if contentLength > 0 {
		req.ContentLength = contentLength
	}

	now := time.Now().UTC()
	amzDate := now.Format("20060102T150405Z")
	dateStamp := now.Format("20060102")

	headers := map[string]string{
		"host":                 host,
		"x-amz-content-sha256": payloadSHA256,
		"x-amz-date":           amzDate,
	}
	for k, v := range extraHeaders {
		lk := strings.ToLower(strings.TrimSpace(k))
		tv := strings.TrimSpace(v)
		if lk != "" && tv != "" {
			headers[lk] = tv
			req.Header.Set(k, tv)
		}
	}
	req.Header.Set("x-amz-content-sha256", payloadSHA256)
	req.Header.Set("x-amz-date", amzDate)

	headerNames := make([]string, 0, len(headers))
	for k := range headers {
		headerNames = append(headerNames, k)
	}
	sort.Strings(headerNames)

	var canonicalHeaders strings.Builder
	for _, k := range headerNames {
		canonicalHeaders.WriteString(k)
		canonicalHeaders.WriteByte(':')
		canonicalHeaders.WriteString(headers[k])
		canonicalHeaders.WriteByte('\n')
	}
	signedHeaders := strings.Join(headerNames, ";")

	canonicalRequest := strings.Join([]string{
		method,
		canonicalURI,
		"",
		canonicalHeaders.String(),
		signedHeaders,
		payloadSHA256,
	}, "\n")

	credentialScope := fmt.Sprintf("%s/%s/s3/aws4_request", dateStamp, c.Region)
	stringToSign := strings.Join([]string{
		"AWS4-HMAC-SHA256",
		amzDate,
		credentialScope,
		sha256Hex(canonicalRequest),
	}, "\n")

	signingKey := deriveSigningKey(c.SecretKey, dateStamp, c.Region, "s3")
	signature := hex.EncodeToString(hmacSHA256(signingKey, stringToSign))
	authHeader := fmt.Sprintf(
		"AWS4-HMAC-SHA256 Credential=%s/%s, SignedHeaders=%s, Signature=%s",
		c.AccessKey,
		credentialScope,
		signedHeaders,
		signature,
	)
	req.Header.Set("Authorization", authHeader)
	return req, nil
}

func deriveSigningKey(secretKey, dateStamp, region, service string) []byte {
	kDate := hmacSHA256([]byte("AWS4"+secretKey), dateStamp)
	kRegion := hmacSHA256(kDate, region)
	kService := hmacSHA256(kRegion, service)
	return hmacSHA256(kService, "aws4_request")
}

func hmacSHA256(key []byte, data string) []byte {
	mac := hmac.New(sha256.New, key)
	_, _ = mac.Write([]byte(data))
	return mac.Sum(nil)
}

func sha256Hex(data string) string {
	sum := sha256.Sum256([]byte(data))
	return hex.EncodeToString(sum[:])
}

func escapeS3Path(path string) string {
	if path == "" {
		return ""
	}
	segments := strings.Split(path, "/")
	for i, seg := range segments {
		segments[i] = awsURIEscape(seg)
	}
	return strings.Join(segments, "/")
}

func awsURIEscape(s string) string {
	var b strings.Builder
	for i := 0; i < len(s); i++ {
		c := s[i]
		if (c >= 'A' && c <= 'Z') || (c >= 'a' && c <= 'z') || (c >= '0' && c <= '9') || c == '-' || c == '_' || c == '.' || c == '~' {
			b.WriteByte(c)
		} else {
			fmt.Fprintf(&b, "%%%02X", c)
		}
	}
	return b.String()
}

func parseS3Error(op, key string, resp *http.Response) error {
	body, _ := io.ReadAll(io.LimitReader(resp.Body, 4096))
	var s3Err s3ErrorResponse
	if len(body) > 0 && xml.Unmarshal(body, &s3Err) == nil && s3Err.Code != "" {
		return fmt.Errorf("s3 %s %q failed (%d %s): %s", op, key, resp.StatusCode, s3Err.Code, s3Err.Message)
	}
	return fmt.Errorf("s3 %s %q failed with HTTP %d", op, key, resp.StatusCode)
}

func contentTypeForPath(path string) string {
	switch strings.ToLower(filepath.Ext(path)) {
	case ".m3u8":
		return "application/vnd.apple.mpegurl"
	case ".mpd":
		return "application/dash+xml"
	case ".ts":
		return "video/mp2t"
	case ".m4s":
		return "video/iso.segment"
	case ".mp4":
		return "video/mp4"
	case ".m4a":
		return "audio/mp4"
	case ".vtt", ".webvtt":
		return "text/vtt"
	case ".jpg", ".jpeg":
		return "image/jpeg"
	case ".png":
		return "image/png"
	default:
		if detected := mime.TypeByExtension(filepath.Ext(path)); detected != "" {
			return detected
		}
		return "application/octet-stream"
	}
}
