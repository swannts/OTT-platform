package handlers

import (
	"bytes"
	"context"
	"crypto/hmac"
	"crypto/rand"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"time"

	"github.com/rs/zerolog/log"
)

type transcodeProfilePayload struct {
	Name             string `json:"name"`
	Heights          []int  `json:"heights"`
	VideoCodec       string `json:"video_codec"`
	AudioBitrateKbps int    `json:"audio_bitrate_kbps"`
}

type transcodeRequest struct {
	AssetID          int64                    `json:"media_asset_id"`
	JobID            int64                    `json:"job_id"`
	TranscodeProfile *transcodeProfilePayload `json:"transcode_profile,omitempty"`
}

type mediaTrack struct {
	ID              int64
	Kind            string
	Language        string
	DisplayName     string
	Role            string
	IsDefault       bool
	IsForced        bool
	IsAccessibility bool
	IsOriginal      bool
	IsDubbed        bool
	SortOrder       int
	Path            string
}

type drmMetadata struct {
	Protected         bool   `json:"protected"`
	Manifest          string `json:"manifest"`
	DashManifest      string `json:"dash_manifest"`
	KeyID             string `json:"key_id"`
	ProtectionSystems string `json:"protection_systems"`
	Scheme            string `json:"scheme"`
	PackagedAt        string `json:"packaged_at"`
}

type probeResult struct {
	Format struct {
		Duration string `json:"duration"`
		Format   string `json:"format_name"`
	} `json:"format"`
	Streams []struct {
		Index     int    `json:"index"`
		CodecType string `json:"codec_type"`
		CodecName string `json:"codec_name"`
		Width     int    `json:"width"`
		Height    int    `json:"height"`
		Language  string `json:"language"`
	} `json:"streams"`
	DRM *drmMetadata `json:"drm,omitempty"`
}

func (h *MediaHandler) handleTranscode(payload json.RawMessage) error {
	var request transcodeRequest
	if err := json.Unmarshal(payload, &request); err != nil {
		return fmt.Errorf("decode transcode request: %w", err)
	}
	if h.db == nil || request.AssetID <= 0 || request.JobID <= 0 {
		return errors.New("transcode request requires a database, asset id, and job id")
	}

	var sourcePath, disk, status, assetStatus, renditionPath string
	var drmRequired bool
	err := h.db.QueryRow(`
		SELECT a.source_path, a.disk, j.status, a.status, COALESCE(a.rendition_path, ''), COALESCE(a.drm_required, 0)
		FROM media_processing_jobs j
		JOIN media_assets a ON a.id = j.media_asset_id
		WHERE j.id = ? AND a.id = ? AND j.type = 'transcode' AND a.deleted_at IS NULL
	`, request.JobID, request.AssetID).Scan(&sourcePath, &disk, &status, &assetStatus, &renditionPath, &drmRequired)
	if err != nil {
		return fmt.Errorf("load transcode job: %w", err)
	}
	if status == "completed" || status == "failed" {
		return nil // at-least-once deliveries are idempotent
	}
	if status != "queued" && status != "processing" {
		return nil // another worker owns the active attempt
	}
	processingTokenBytes := make([]byte, 16)
	if _, err := rand.Read(processingTokenBytes); err != nil {
		return fmt.Errorf("create transcode ownership token: %w", err)
	}
	processingToken := hex.EncodeToString(processingTokenBytes)

	result, err := h.db.Exec(`
		UPDATE media_processing_jobs SET status = 'processing', processing_token = ?, attempts = attempts + 1,
			started_at = NOW(), stage = 'claiming', progress = 1, worker_name = ?, failure_code = NULL, failure_message = NULL, updated_at = NOW()
		WHERE id = ? AND (status = 'queued' OR (status = 'processing' AND updated_at < DATE_SUB(NOW(), INTERVAL 15 MINUTE)))
	`, processingToken, workerName(), request.JobID)
	if err != nil {
		return fmt.Errorf("claim transcode job: %w", err)
	}
	claimed, _ := result.RowsAffected()
	if claimed != 1 {
		return nil
	}
	h.emitOperationalEvent("transcode_started", "info", fmt.Sprintf("Started transcode job %d for media asset %d", request.JobID, request.AssetID))
	preserveActive := assetStatus == "ready" && renditionPath != ""
	if !preserveActive {
		if _, err := h.db.Exec(`UPDATE media_assets SET status = 'processing', failure_code = NULL, updated_at = NOW() WHERE id = ? AND deleted_at IS NULL`, request.AssetID); err != nil {
			return fmt.Errorf("mark media asset processing: %w", err)
		}
	}

	outputDir := ""
	workDir := ""
	cleanupTemp := func() {
		if workDir != "" {
			_ = os.RemoveAll(workDir)
		}
		if isObjectStorage(disk) && outputDir != "" {
			_ = os.RemoveAll(outputDir)
		}
	}
	defer cleanupTemp()

	failure := func(code string, cause error) error {
		if outputDir != "" {
			_ = os.RemoveAll(outputDir)
		}
		if workDir != "" {
			_ = os.RemoveAll(workDir)
		}
		result, updateErr := h.db.Exec(`
			UPDATE media_processing_jobs SET status = 'failed', processing_token = NULL, failure_code = ?, completed_at = NOW(), updated_at = NOW()
			WHERE id = ? AND status = 'processing' AND processing_token = ?
		`, code, request.JobID, processingToken)
		if updateErr != nil {
			return fmt.Errorf("mark failed transcode: %w (processing error: %v)", updateErr, cause)
		}
		owned, _ := result.RowsAffected()
		if owned != 1 {
			return nil // lease was reclaimed; this worker no longer owns the job
		}
		if !preserveActive {
			_, updateErr = h.db.Exec(`UPDATE media_assets SET status = 'failed', failure_code = ?, updated_at = NOW() WHERE id = ? AND deleted_at IS NULL`, code, request.AssetID)
			if updateErr != nil {
				return fmt.Errorf("mark failed media asset: %w", updateErr)
			}
		}
		_, updateErr = h.db.Exec(`UPDATE media_processing_jobs SET failure_message = ? WHERE id = ? AND status = 'failed'`, publicFailureMessage(code), request.JobID)
		if updateErr != nil {
			return fmt.Errorf("store sanitized transcode failure message: %w", updateErr)
		}
		_, updateErr = h.db.Exec(`INSERT INTO admin_audit_logs (actor_id, action, resource_type, resource_id, request_id, after_values, outcome, created_at) VALUES (NULL, 'media.transcode.failed', ?, ?, ?, ?, 'failure', NOW())`, "App\\Models\\MediaAsset", fmt.Sprint(request.AssetID), fmt.Sprintf("worker-job-%d", request.JobID), fmt.Sprintf(`{"failure_code":%q}`, code))
		if updateErr != nil {
			return fmt.Errorf("record failed transcode audit: %w", updateErr)
		}
		h.emitOperationalEvent("transcode_failed", "error", fmt.Sprintf("Transcode job %d failed for media asset %d: %s", request.JobID, request.AssetID, code))
		log.Error().Err(cause).Int64("media_asset_id", request.AssetID).Int64("job_id", request.JobID).Msg("Media transcoding failed")
		return nil
	}

	if disk != "private" && !isObjectStorage(disk) {
		return failure("unsupported_storage", errors.New("transcoding requires private, s3, or r2 storage"))
	}
	if isObjectStorage(disk) && (h.s3Client == nil || !h.s3Client.Configured()) {
		return failure("unsupported_storage", errors.New("S3/R2 storage client is not configured"))
	}

	timeoutCtx, timeoutCancel := context.WithTimeout(context.Background(), 6*time.Hour)
	ctx, cancel := context.WithCancel(timeoutCtx)
	defer timeoutCancel()
	defer cancel()
	leaseDone := make(chan struct{})
	go func() {
		defer close(leaseDone)
		ticker := time.NewTicker(5 * time.Second)
		defer ticker.Stop()
		for {
			select {
			case <-ctx.Done():
				return
			case <-ticker.C:
				heartbeat, heartbeatErr := h.db.Exec(`UPDATE media_processing_jobs SET updated_at = NOW() WHERE id = ? AND status = 'processing' AND processing_token = ?`, request.JobID, processingToken)
				if heartbeatErr != nil {
					log.Error().Err(heartbeatErr).Int64("job_id", request.JobID).Msg("Media processing lease heartbeat failed")
				} else if affected, rowsErr := heartbeat.RowsAffected(); rowsErr == nil && affected == 0 {
					cancel()
				}
			}
		}
	}()
	defer func() { cancel(); <-leaseDone }()

	var source string
	if isObjectStorage(disk) {
		sourceKey, keyErr := safeRelativeObjectKey(sourcePath)
		if keyErr != nil {
			return failure("invalid_source_path", keyErr)
		}
		workDir, err = os.MkdirTemp("", "ott-transcode-src-*")
		if err != nil {
			return failure("source_unavailable", err)
		}
		ext := filepath.Ext(sourceKey)
		if ext == "" {
			ext = ".mp4"
		}
		source = filepath.Join(workDir, "source"+ext)
		if err := h.s3Client.GetObject(ctx, sourceKey, source); err != nil {
			return failure("source_unavailable", err)
		}
	} else {
		source, err = safeMediaPath(h.privateStoragePath, sourcePath)
		if err != nil {
			return failure("invalid_source_path", err)
		}
		info, statErr := os.Stat(source)
		if statErr != nil || !info.Mode().IsRegular() {
			return failure("source_unavailable", errors.New("private media source is unavailable"))
		}
	}

	if !h.reportProgress(request.JobID, processingToken, "probing_source", 5) {
		return nil
	}
	metadata, err := probeMedia(ctx, source)
	if err != nil {
		return failure("probe_failed", err)
	}
	if metadata.Format.Duration == "" || len(metadata.Streams) == 0 {
		return failure("invalid_media_metadata", errors.New("media source has no valid streams or duration"))
	}
	tracks, err := h.loadTracks(request.AssetID)
	if err != nil {
		return failure("track_load_failed", err)
	}
	for index := range tracks {
		if isObjectStorage(disk) {
			trackKey, keyErr := safeRelativeObjectKey(tracks[index].Path)
			if keyErr != nil {
				return failure("invalid_track_path", keyErr)
			}
			localTrack := filepath.Join(workDir, fmt.Sprintf("track-%d%s", tracks[index].ID, filepath.Ext(trackKey)))
			if err := h.s3Client.GetObject(ctx, trackKey, localTrack); err != nil {
				return failure("track_unavailable", err)
			}
			tracks[index].Path = localTrack
		} else {
			tracks[index].Path, err = safeMediaPath(h.privateStoragePath, tracks[index].Path)
			if err != nil {
				return failure("invalid_track_path", err)
			}
			info, statErr := os.Stat(tracks[index].Path)
			if statErr != nil || !info.Mode().IsRegular() {
				return failure("track_unavailable", errors.New("a selected media track is unavailable"))
			}
		}
	}
	outputRel := filepath.ToSlash(filepath.Join("media", "renditions", fmt.Sprint(request.AssetID), fmt.Sprint(request.JobID), processingToken))
	if isObjectStorage(disk) {
		outputDir, err = os.MkdirTemp("", "ott-transcode-out-*")
		if err != nil {
			return failure("output_unavailable", err)
		}
	} else {
		outputDir, err = safeMediaPath(h.privateStoragePath, outputRel)
		if err != nil {
			return failure("invalid_output_path", err)
		}
		if err := os.MkdirAll(outputDir, 0750); err != nil {
			return failure("output_unavailable", err)
		}
	}
	keyInfoPath, keyCleanup, err := prepareHLSKeyInfo(h.hlsEncryptionKeyHex, h.hlsEncryptionKeyURL)
	if err != nil {
		return failure("hls_key_invalid", err)
	}
	defer keyCleanup()

	if !h.reportProgress(request.JobID, processingToken, "packaging_hls", 15) {
		_ = os.RemoveAll(outputDir)
		return nil
	}
	targetHeights := h.transcodeHeights
	if request.TranscodeProfile != nil && len(request.TranscodeProfile.Heights) > 0 {
		targetHeights = request.TranscodeProfile.Heights
	}
	if err := transcodeHLS(ctx, source, outputDir, metadata, tracks, targetHeights, h.transcodeBitrates, h.h264Preset, keyInfoPath); err != nil {
		return failure("hls_packaging_failed", err)
	}
	if !h.reportProgress(request.JobID, processingToken, "packaging_dash", 65) {
		_ = os.RemoveAll(outputDir)
		return nil
	}
	if err := transcodeDASH(ctx, source, outputDir, metadata, tracks, h.h264Preset); err != nil {
		return failure("dash_packaging_failed", err)
	}
	if !h.reportProgress(request.JobID, processingToken, "generating_poster", 90) {
		_ = os.RemoveAll(outputDir)
		return nil
	}
	if err := makePoster(ctx, source, outputDir); err != nil {
		return failure("poster_generation_failed", err)
	}
	drmEnabled := drmRequired || strings.EqualFold(strings.TrimSpace(os.Getenv("DRM_PACKAGING_ENABLED")), "true")
	if drmEnabled {
		if !h.reportProgress(request.JobID, processingToken, "packaging_drm", 92) {
			_ = os.RemoveAll(outputDir)
			return nil
		}
		drmMeta, drmErr := packageCommercialDRM(ctx, source, outputDir, tracks, targetHeights, request.AssetID, request.JobID)
		if drmErr != nil {
			return failure("drm_packager_unavailable", drmErr)
		}
		metadata.DRM = drmMeta
	}
	if isObjectStorage(disk) {
		if !h.reportProgress(request.JobID, processingToken, "uploading_renditions", 95) {
			return nil
		}
		if err := h.s3Client.UploadDirectory(ctx, outputDir, outputRel); err != nil {
			return failure("upload_failed", err)
		}
		masterSize, err := h.s3Client.HeadObject(ctx, outputRel+"/master.m3u8")
		if err != nil || masterSize <= 0 {
			if err == nil {
				err = errors.New("uploaded master.m3u8 is empty")
			}
			return failure("upload_failed", err)
		}
		if drmEnabled {
			for _, drmFile := range []string{"drm_master.m3u8", "drm_manifest.mpd"} {
				drmSize, drmHeadErr := h.s3Client.HeadObject(ctx, outputRel+"/"+drmFile)
				if drmHeadErr != nil || drmSize <= 0 {
					if drmHeadErr == nil {
						drmHeadErr = fmt.Errorf("uploaded %s is empty", drmFile)
					}
					return failure("upload_failed", drmHeadErr)
				}
			}
		}
	}
	encoded, err := json.Marshal(metadata)
	if err != nil {
		return failure("metadata_encoding_failed", err)
	}
	tx, err := h.db.Begin()
	if err != nil {
		return fmt.Errorf("begin media completion transaction: %w", err)
	}
	result, err = tx.Exec(`
		UPDATE media_assets SET status = 'ready', metadata = ?, rendition_path = ?, ready_at = NOW(), failure_code = NULL, quality_status = 'awaiting_manual_review', updated_at = NOW()
		WHERE id = ? AND deleted_at IS NULL AND (status = 'processing' OR (status = 'ready' AND ? = 1))
	`, encoded, outputRel, request.AssetID, preserveActive)
	if err != nil {
		_ = tx.Rollback()
		return fmt.Errorf("store media metadata: %w", err)
	}
	assetOwned, _ := result.RowsAffected()
	if assetOwned != 1 {
		_ = tx.Rollback()
		_ = os.RemoveAll(outputDir)
		return nil
	}
	result, err = tx.Exec(`
		UPDATE media_processing_jobs SET status = 'completed', stage = 'complete', progress = 100, processing_token = NULL, completed_at = NOW(), failure_code = NULL, failure_message = NULL, updated_at = NOW()
		WHERE id = ? AND status = 'processing' AND processing_token = ?
	`, request.JobID, processingToken)
	if err != nil {
		_ = tx.Rollback()
		return fmt.Errorf("complete media job: %w", err)
	}
	owned, _ := result.RowsAffected()
	if owned != 1 {
		_ = tx.Rollback()
		_ = os.RemoveAll(outputDir)
		return nil // a reclaimed job must not be completed by its previous worker
	}
	if _, err := tx.Exec(`INSERT INTO admin_audit_logs (actor_id, action, resource_type, resource_id, request_id, after_values, outcome, created_at) VALUES (NULL, 'media.transcode.completed', ?, ?, ?, ?, 'success', NOW())`, "App\\Models\\MediaAsset", fmt.Sprint(request.AssetID), fmt.Sprintf("worker-job-%d", request.JobID), `{"status":"ready"}`); err != nil {
		_ = tx.Rollback()
		return fmt.Errorf("record completed transcode audit: %w", err)
	}
	if err := tx.Commit(); err != nil {
		return fmt.Errorf("commit media processing state: %w", err)
	}
	h.emitOperationalEvent("transcode_completed", "info", fmt.Sprintf("Completed transcode job %d for media asset %d", request.JobID, request.AssetID))
	return nil
}

func (h *MediaHandler) emitOperationalEvent(eventCode, severity, summary string) {
	if h.db == nil {
		return
	}
	now := time.Now().UTC().Format("2006-01-02 15:04:05")
	if _, err := h.db.Exec(
		`INSERT INTO operations_events (event_code, service, severity, summary, window_started_at, occurrence_count, created_at) VALUES (?, 'media-worker', ?, ?, ?, 1, ?)`,
		eventCode, severity, summary, now, now,
	); err != nil {
		log.Warn().Err(err).Str("event_code", eventCode).Msg("Non-fatal: unable to record worker operational telemetry")
	}
}

func (h *MediaHandler) loadTracks(assetID int64) ([]mediaTrack, error) {
	rows, err := h.db.Query(`SELECT id, kind, language, COALESCE(display_name, original_name), role, is_default, is_forced, is_accessibility, is_original, is_dubbed, sort_order, path FROM media_asset_tracks WHERE media_asset_id = ? AND deleted_at IS NULL ORDER BY sort_order, id`, assetID)
	if err != nil {
		return nil, fmt.Errorf("query media asset tracks: %w", err)
	}
	defer rows.Close()

	tracks := make([]mediaTrack, 0, 8)
	for rows.Next() {
		var track mediaTrack
		if err := rows.Scan(&track.ID, &track.Kind, &track.Language, &track.DisplayName, &track.Role, &track.IsDefault, &track.IsForced, &track.IsAccessibility, &track.IsOriginal, &track.IsDubbed, &track.SortOrder, &track.Path); err != nil {
			return nil, fmt.Errorf("read media asset track: %w", err)
		}
		if track.Kind != "audio" && track.Kind != "subtitle" {
			return nil, errors.New("media asset contains an unsupported track type")
		}
		tracks = append(tracks, track)
	}
	return tracks, rows.Err()
}

func (h *MediaHandler) reportProgress(jobID int64, token, stage string, progress int) bool {
	result, err := h.db.Exec(`UPDATE media_processing_jobs SET stage = ?, progress = ?, updated_at = NOW() WHERE id = ? AND status = 'processing' AND processing_token = ?`, stage, progress, jobID, token)
	if err != nil {
		log.Error().Err(err).Int64("job_id", jobID).Msg("Could not report media processing progress")
		return true
	}
	affected, err := result.RowsAffected()
	return err != nil || affected == 1
}

func workerName() string {
	name, err := os.Hostname()
	if err != nil || strings.TrimSpace(name) == "" {
		return "media-worker"
	}
	return name
}

func publicFailureMessage(code string) string {
	messages := map[string]string{
		"unsupported_storage":      "The configured storage provider is not supported by the media worker.",
		"invalid_source_path":      "The source file path is invalid.",
		"source_unavailable":       "The private source file is unavailable.",
		"probe_failed":             "Media metadata could not be read.",
		"invalid_media_metadata":   "The source does not contain valid playable streams.",
		"track_load_failed":        "One or more audio or subtitle tracks could not be loaded.",
		"invalid_track_path":       "An audio or subtitle track path is invalid.",
		"track_unavailable":        "An audio or subtitle track is unavailable.",
		"output_unavailable":       "A private rendition directory could not be created.",
		"hls_key_invalid":          "HLS encryption key configuration is invalid.",
		"hls_packaging_failed":     "HLS renditions could not be generated.",
		"dash_packaging_failed":    "DASH renditions could not be generated.",
		"poster_generation_failed": "The video poster could not be generated.",
		"drm_packager_unavailable": "Commercial DRM packaging is unavailable or misconfigured.",
		"upload_failed":            "Generated renditions could not be uploaded to object storage.",
		"metadata_encoding_failed": "Media metadata could not be saved.",
	}
	if message, ok := messages[code]; ok {
		return message
	}
	return "Media processing failed. Review the failure code and retry after correcting the source or configuration."
}

func safeMediaPath(root, relative string) (string, error) {
	if root == "" || relative == "" || filepath.IsAbs(relative) {
		return "", errors.New("media path must be relative to the configured private storage root")
	}
	clean := filepath.Clean(filepath.FromSlash(relative))
	if clean == "." || clean == ".." || strings.HasPrefix(clean, ".."+string(filepath.Separator)) {
		return "", errors.New("media path escapes the configured private storage root")
	}
	rootAbs, err := filepath.Abs(root)
	if err != nil {
		return "", err
	}
	pathAbs, err := filepath.Abs(filepath.Join(rootAbs, clean))
	if err != nil {
		return "", err
	}
	rel, err := filepath.Rel(rootAbs, pathAbs)
	if err != nil || rel == ".." || strings.HasPrefix(rel, ".."+string(filepath.Separator)) {
		return "", errors.New("media path escapes the configured private storage root")
	}
	return pathAbs, nil
}

func probeMedia(ctx context.Context, source string) (probeResult, error) {
	var result probeResult
	ctx, cancel := context.WithTimeout(ctx, 2*time.Minute)
	defer cancel()
	cmd := exec.CommandContext(ctx, "ffprobe", "-v", "error", "-show_entries", "format=duration,format_name:stream=index,codec_type,codec_name,width,height:stream_tags=language", "-of", "json", source)
	output, err := cmd.Output()
	if err != nil {
		return result, fmt.Errorf("ffprobe failed: %w", err)
	}
	if err := json.Unmarshal(output, &result); err != nil {
		return result, fmt.Errorf("decode ffprobe metadata: %w", err)
	}
	return result, nil
}

func isObjectStorage(disk string) bool {
	return disk == "s3" || disk == "r2"
}

func safeRelativeObjectKey(raw string) (string, error) {
	trimmed := strings.TrimSpace(raw)
	if trimmed == "" || strings.HasPrefix(trimmed, "/") || strings.ContainsRune(trimmed, '\x00') || strings.Contains(trimmed, "\\") {
		return "", errors.New("object storage key must be a non-empty relative key")
	}
	for _, seg := range strings.Split(trimmed, "/") {
		if seg == "" || seg == "." || seg == ".." {
			return "", errors.New("object storage key contains an invalid path segment")
		}
	}
	return trimmed, nil
}

func prepareHLSKeyInfo(keyHex, keyURL string) (string, func(), error) {
	noop := func() {}
	keyHex = strings.TrimSpace(keyHex)
	keyURL = strings.TrimSpace(keyURL)
	if keyHex == "" && keyURL == "" {
		return "", noop, nil
	}
	if keyHex == "" || keyURL == "" {
		return "", noop, errors.New("both HLS_ENCRYPTION_KEY_HEX and HLS_ENCRYPTION_KEY_URL must be configured together")
	}
	keyBytes, err := hex.DecodeString(keyHex)
	if err != nil || len(keyBytes) != 16 {
		return "", noop, errors.New("HLS_ENCRYPTION_KEY_HEX must be a 32-character (16-byte) hex string")
	}
	keyDir, err := os.MkdirTemp("", "ott-hls-key-*")
	if err != nil {
		return "", noop, err
	}
	cleanup := func() { _ = os.RemoveAll(keyDir) }
	keyFile := filepath.Join(keyDir, "enc.key")
	if err := os.WriteFile(keyFile, keyBytes, 0600); err != nil {
		cleanup()
		return "", noop, err
	}
	keyInfoPath := filepath.Join(keyDir, "enc.keyinfo")
	keyInfoContent := fmt.Sprintf("%s\n%s\n", keyURL, keyFile)
	if err := os.WriteFile(keyInfoPath, []byte(keyInfoContent), 0600); err != nil {
		cleanup()
		return "", noop, err
	}
	return keyInfoPath, cleanup, nil
}

func transcodeHLS(ctx context.Context, source, outputDir string, metadata probeResult, tracks []mediaTrack, heights []int, bitrates map[int]int, preset, keyInfoPath string) error {
	maxHeight := 0
	for _, stream := range metadata.Streams {
		if stream.CodecType == "video" && stream.Height > maxHeight {
			maxHeight = stream.Height
		}
	}
	if maxHeight < 1 {
		return errors.New("source has no video stream")
	}
	qualities := make([]struct{ height, bandwidth int }, 0, len(heights))
	for _, height := range heights {
		bitrate := bitrates[height]
		if bitrate <= 0 {
			bitrate = max(400, height*4)
		}
		qualities = append(qualities, struct{ height, bandwidth int }{height, bitrate * 1000})
	}
	selected := make([]struct{ height, bandwidth int }, 0, len(qualities))
	for _, quality := range qualities {
		if quality.height <= maxHeight {
			selected = append(selected, quality)
		}
	}
	if len(selected) == 0 {
		selected = append(selected, struct{ height, bandwidth int }{maxHeight, 450000})
	}
	audioNames := make([]string, 0, len(tracks)+len(metadata.Streams))
	subtitleNames := make([]string, 0, len(tracks))
	for _, stream := range metadata.Streams {
		if stream.CodecType != "audio" {
			continue
		}
		name := fmt.Sprintf("audio-source-%d", stream.Index)
		if err := packageHLSAudio(ctx, source, filepath.Join(outputDir, name+".m3u8"), filepath.Join(outputDir, name+"_%05d.ts"), fmt.Sprintf("0:%d", stream.Index), keyInfoPath); err != nil {
			return fmt.Errorf("package source audio stream: %w", err)
		}
		audioNames = append(audioNames, name)
	}
	for _, track := range tracks {
		name := fmt.Sprintf("track-%d", track.ID)
		switch track.Kind {
		case "audio":
			if err := packageHLSAudio(ctx, track.Path, filepath.Join(outputDir, name+".m3u8"), filepath.Join(outputDir, name+"_%05d.ts"), "0:a:0", keyInfoPath); err != nil {
				return fmt.Errorf("package external audio track: %w", err)
			}
			audioNames = append(audioNames, name)
		case "subtitle":
			playlist := filepath.Join(outputDir, name+".m3u8")
			segments := filepath.Join(outputDir, name+"_%05d.vtt")
			if err := runMediaCommand(ctx, "ffmpeg", "-hide_banner", "-loglevel", "error", "-nostdin", "-y", "-i", track.Path, "-map", "0:s:0", "-c:s", "webvtt", "-f", "hls", "-hls_time", "6", "-hls_playlist_type", "vod", "-hls_segment_filename", segments, playlist); err != nil {
				return fmt.Errorf("package subtitle track: %w", err)
			}
			subtitleNames = append(subtitleNames, name)
		}
	}

	master := []string{"#EXTM3U", "#EXT-X-VERSION:3"}
	defaultAudioName := ""
	if len(audioNames) > 0 {
		defaultAudioName = audioNames[0]
	}
	for _, track := range tracks {
		if track.Kind == "audio" && track.IsDefault {
			defaultAudioName = fmt.Sprintf("track-%d", track.ID)
		}
	}
	for index, name := range audioNames {
		language := "und"
		if index < len(metadata.Streams) {
			for _, stream := range metadata.Streams {
				if stream.CodecType == "audio" && fmt.Sprintf("audio-source-%d", stream.Index) == name && stream.Language != "" {
					language = stream.Language
					break
				}
			}
		}
		for _, track := range tracks {
			if track.Kind == "audio" && fmt.Sprintf("track-%d", track.ID) == name {
				language = track.Language
				break
			}
		}
		defaultAttr := "NO"
		if name == defaultAudioName || (defaultAudioName == "" && index == 0) {
			defaultAttr = "YES"
		}
		trackName := language
		for _, track := range tracks {
			if track.Kind == "audio" && fmt.Sprintf("track-%d", track.ID) == name && track.DisplayName != "" {
				trackName = track.DisplayName
			}
		}
		master = append(master, fmt.Sprintf("#EXT-X-MEDIA:TYPE=AUDIO,GROUP-ID=\"audios\",NAME=\"%s\",LANGUAGE=\"%s\",DEFAULT=%s,AUTOSELECT=YES,URI=\"%s.m3u8\"", hlsAttribute(trackName), hlsAttribute(language), defaultAttr, name))
	}
	for _, name := range subtitleNames {
		language := "und"
		trackName := "und"
		forced := "NO"
		characteristics := ""
		for _, track := range tracks {
			if track.Kind == "subtitle" && fmt.Sprintf("track-%d", track.ID) == name {
				language = track.Language
				trackName = track.DisplayName
				if track.IsForced {
					forced = "YES"
				}
				if track.IsAccessibility {
					characteristics = ",CHARACTERISTICS=\"public.accessibility.transcribes-spoken-dialog\""
				}
				break
			}
		}
		if trackName == "" {
			trackName = language
		}
		master = append(master, fmt.Sprintf("#EXT-X-MEDIA:TYPE=SUBTITLES,GROUP-ID=\"subs\",NAME=\"%s\",LANGUAGE=\"%s\",DEFAULT=NO,AUTOSELECT=YES,FORCED=%s%s,URI=\"%s.m3u8\"", hlsAttribute(trackName), hlsAttribute(language), forced, characteristics, name))
	}
	for _, quality := range selected {
		name := fmt.Sprintf("%dp", quality.height)
		playlist := filepath.Join(outputDir, name+".m3u8")
		segments := filepath.Join(outputDir, name+"_%05d.ts")
		filter := fmt.Sprintf("scale=-2:%d:force_original_aspect_ratio=decrease", quality.height)
		args := []string{"-hide_banner", "-loglevel", "error", "-nostdin", "-y", "-i", source, "-map", "0:v:0", "-an", "-vf", filter, "-c:v", "libx264", "-preset", preset, "-pix_fmt", "yuv420p", "-b:v", fmt.Sprintf("%dk", quality.bandwidth/1000), "-f", "hls", "-hls_time", "6", "-hls_playlist_type", "vod"}
		if keyInfoPath != "" {
			args = append(args, "-hls_key_info_file", keyInfoPath)
		}
		args = append(args, "-hls_segment_filename", segments, playlist)
		if err := runMediaCommand(ctx, "ffmpeg", args...); err != nil {
			return fmt.Errorf("encode %s rendition: %w", name, err)
		}
		sourceWidth, sourceHeight := 16, 9
		for _, stream := range metadata.Streams {
			if stream.CodecType == "video" && stream.Width > 0 && stream.Height > 0 {
				sourceWidth, sourceHeight = stream.Width, stream.Height
				break
			}
		}
		width := quality.height * sourceWidth / sourceHeight
		width -= width % 2
		attributes := fmt.Sprintf("BANDWIDTH=%d,RESOLUTION=%dx%d", quality.bandwidth, width, quality.height)
		if len(audioNames) > 0 {
			attributes += ",AUDIO=\"audios\""
		}
		if len(subtitleNames) > 0 {
			attributes += ",SUBTITLES=\"subs\""
		}
		master = append(master, "#EXT-X-STREAM-INF:"+attributes, name+".m3u8")
	}
	return os.WriteFile(filepath.Join(outputDir, "master.m3u8"), []byte(strings.Join(master, "\n")+"\n"), 0640)
}

func packageHLSAudio(ctx context.Context, source, playlist, segments, streamMap, keyInfoPath string) error {
	args := []string{"-hide_banner", "-loglevel", "error", "-nostdin", "-y", "-i", source, "-map", streamMap, "-vn", "-c:a", "aac", "-b:a", "128k", "-f", "hls", "-hls_time", "6", "-hls_playlist_type", "vod"}
	if keyInfoPath != "" {
		args = append(args, "-hls_key_info_file", keyInfoPath)
	}
	args = append(args, "-hls_segment_filename", segments, playlist)
	return runMediaCommand(ctx, "ffmpeg", args...)
}

func hlsAttribute(value string) string {
	return strings.NewReplacer("\r", " ", "\n", " ", "\"", "'").Replace(value)
}

func transcodeDASH(ctx context.Context, source, outputDir string, metadata probeResult, tracks []mediaTrack, preset string) error {
	args := []string{"-hide_banner", "-loglevel", "error", "-nostdin", "-y", "-i", source}
	type externalAudioInput struct {
		index    int
		language string
	}
	audioInputs := make([]externalAudioInput, 0, len(tracks))
	inputIndex := 1
	for _, track := range tracks {
		if track.Kind != "audio" {
			continue
		}
		args = append(args, "-i", track.Path)
		audioInputs = append(audioInputs, externalAudioInput{index: inputIndex, language: track.Language})
		inputIndex++
	}
	args = append(args, "-map", "0:v:0", "-map", "0:a?", "-c:v", "libx264", "-preset", preset, "-pix_fmt", "yuv420p", "-c:a", "aac")
	sourceAudioCount := 0
	for _, stream := range metadata.Streams {
		if stream.CodecType == "audio" {
			sourceAudioCount++
		}
	}
	for i, audio := range audioInputs {
		args = append(args, "-map", fmt.Sprintf("%d:a:0", audio.index), fmt.Sprintf("-metadata:s:a:%d", sourceAudioCount+i), "language="+audio.language)
	}
	args = append(args, "-f", "dash", "-seg_duration", "6", filepath.Join(outputDir, "manifest.mpd"))
	return runMediaCommand(ctx, "ffmpeg", args...)
}

func makePoster(ctx context.Context, source, outputDir string) error {
	return runMediaCommand(ctx, "ffmpeg", "-hide_banner", "-loglevel", "error", "-nostdin", "-y", "-ss", "2", "-i", source, "-frames:v", "1", "-vf", "scale=640:-2", filepath.Join(outputDir, "poster.jpg"))
}

func runMediaCommand(parent context.Context, binary string, args ...string) error {
	ctx, cancel := context.WithTimeout(parent, 4*time.Hour)
	defer cancel()
	cmd := exec.CommandContext(ctx, binary, args...)
	cmd.Stdout = nil
	cmd.Stderr = nil // avoid logging source URLs, metadata, or provider credentials
	if err := cmd.Run(); err != nil {
		return fmt.Errorf("%s process failed: %w", binary, err)
	}
	return nil
}

func isValidHex32(value string) bool {
	if len(value) != 32 {
		return false
	}
	_, err := hex.DecodeString(value)
	return err == nil
}

type drmProvisionResponse struct {
	KeyID             string `json:"key_id"`
	KeyHex            string `json:"key_hex"`
	ProtectionSystems string `json:"protection_systems"`
}

func provisionDRMKeys(ctx context.Context, assetID, jobID int64) (kidHex, keyHex, protectionSystems string, err error) {
	protectionSystems = strings.TrimSpace(os.Getenv("DRM_PROTECTION_SYSTEMS"))
	if provisionURL := strings.TrimSpace(os.Getenv("DRM_KEY_PROVISION_URL")); provisionURL != "" {
		reqPayload, marshalErr := json.Marshal(struct {
			AssetID int64 `json:"asset_id"`
			JobID   int64 `json:"job_id"`
		}{
			AssetID: assetID,
			JobID:   jobID,
		})
		if marshalErr != nil {
			return "", "", "", fmt.Errorf("encode DRM key provision request: %w", marshalErr)
		}
		reqCtx, cancel := context.WithTimeout(ctx, 15*time.Second)
		defer cancel()
		req, reqErr := http.NewRequestWithContext(reqCtx, http.MethodPost, provisionURL, bytes.NewReader(reqPayload))
		if reqErr != nil {
			return "", "", "", fmt.Errorf("build DRM key provision request: %w", reqErr)
		}
		req.Header.Set("Content-Type", "application/json")
		if secret := strings.TrimSpace(os.Getenv("DRM_KEY_PROVISION_SECRET")); secret != "" {
			req.Header.Set("Authorization", "Bearer "+secret)
			mac := hmac.New(sha256.New, []byte(secret))
			mac.Write(reqPayload)
			req.Header.Set("X-DRM-Signature", hex.EncodeToString(mac.Sum(nil)))
		}
		resp, doErr := (&http.Client{Timeout: 15 * time.Second}).Do(req)
		if doErr != nil {
			return "", "", "", fmt.Errorf("DRM key provision request failed: %w", doErr)
		}
		defer resp.Body.Close()
		body, readErr := io.ReadAll(io.LimitReader(resp.Body, 64*1024))
		if readErr != nil {
			return "", "", "", fmt.Errorf("read DRM key provision response: %w", readErr)
		}
		if resp.StatusCode < 200 || resp.StatusCode >= 300 {
			return "", "", "", fmt.Errorf("DRM key provision endpoint returned status %d", resp.StatusCode)
		}
		var parsed drmProvisionResponse
		if unmarshalErr := json.Unmarshal(body, &parsed); unmarshalErr != nil {
			return "", "", "", fmt.Errorf("decode DRM key provision response: %w", unmarshalErr)
		}
		kidHex = strings.TrimSpace(parsed.KeyID)
		keyHex = strings.TrimSpace(parsed.KeyHex)
		if !isValidHex32(kidHex) || !isValidHex32(keyHex) {
			return "", "", "", errors.New("DRM key provision endpoint returned invalid 32-hex-char keys")
		}
		if ps := strings.TrimSpace(parsed.ProtectionSystems); ps != "" {
			protectionSystems = ps
		}
	} else {
		if strings.EqualFold(strings.TrimSpace(os.Getenv("APP_ENV")), "production") || strings.EqualFold(strings.TrimSpace(os.Getenv("WORKER_ENV")), "production") {
			return "", "", "", errors.New("commercial DRM packaging in production requires DRM_KEY_PROVISION_URL; global raw-key fallback is disabled")
		}
		keyHex = strings.TrimSpace(os.Getenv("DRM_ENCRYPTION_KEY_HEX"))
		kidHex = strings.TrimSpace(os.Getenv("DRM_ENCRYPTION_KID_HEX"))
		if !isValidHex32(keyHex) || !isValidHex32(kidHex) {
			return "", "", "", errors.New("commercial DRM packaging requires 32-hex-char DRM_ENCRYPTION_KEY_HEX and DRM_ENCRYPTION_KID_HEX")
		}
	}
	if protectionSystems == "" {
		protectionSystems = "Widevine,PlayReady"
	}
	return kidHex, keyHex, protectionSystems, nil
}

// packageCommercialDRM invokes Shaka Packager for CENC/CBCS packaging when
// DRM_PACKAGING_ENABLED=true. Clear-key AES-128 HLS (prepareHLSKeyInfo) is kept
// strictly separate and is never treated as commercial DRM.
func packageCommercialDRM(ctx context.Context, source, outputDir string, tracks []mediaTrack, heights []int, assetID, jobID int64) (*drmMetadata, error) {
	packagerBin := strings.TrimSpace(os.Getenv("SHAKA_PACKAGER_BIN"))
	if packagerBin == "" {
		packagerBin = "packager"
	}
	if _, err := exec.LookPath(packagerBin); err != nil {
		return nil, fmt.Errorf("shaka packager binary %q not available: %w", packagerBin, err)
	}

	kidHex, keyHex, protectionSystems, err := provisionDRMKeys(ctx, assetID, jobID)
	if err != nil {
		return nil, err
	}

	targetHeights := heights
	if len(targetHeights) == 0 {
		targetHeights = []int{480, 720, 1080}
	}

	drmTempDir, err := os.MkdirTemp("", "ott-drm-src-*")
	if err != nil {
		return nil, fmt.Errorf("create DRM temp directory: %w", err)
	}
	defer os.RemoveAll(drmTempDir)

	args := make([]string, 0, len(targetHeights)+len(tracks)+10)
	for _, height := range targetHeights {
		if height <= 0 {
			continue
		}
		tempVideo := filepath.Join(drmTempDir, fmt.Sprintf("src_%dp.mp4", height))
		hlsPlaylist := filepath.Join(outputDir, fmt.Sprintf("%dp.m3u8", height))
		if info, statErr := os.Stat(hlsPlaylist); statErr == nil && info.Mode().IsRegular() {
			if remuxErr := runMediaCommand(ctx, "ffmpeg", "-hide_banner", "-loglevel", "error", "-nostdin", "-y", "-i", hlsPlaylist, "-c:v", "copy", "-an", "-movflags", "+faststart", tempVideo); remuxErr != nil {
				return nil, fmt.Errorf("remux %dp stream for DRM: %w", height, remuxErr)
			}
		} else {
			scaleFilter := fmt.Sprintf("scale=-2:%d:force_original_aspect_ratio=decrease", height)
			if scaleErr := runMediaCommand(ctx, "ffmpeg", "-hide_banner", "-loglevel", "error", "-nostdin", "-y", "-i", source, "-map", "0:v:0", "-an", "-vf", scaleFilter, "-c:v", "libx264", "-preset", "veryfast", "-pix_fmt", "yuv420p", "-movflags", "+faststart", tempVideo); scaleErr != nil {
				return nil, fmt.Errorf("scale %dp stream for DRM: %w", height, scaleErr)
			}
		}
		args = append(args, fmt.Sprintf("in=%s,stream=video,output=%s", tempVideo, filepath.Join(outputDir, fmt.Sprintf("drm_%dp.mp4", height))))
	}

	if probed, probeErr := probeMedia(ctx, source); probeErr == nil {
		for _, stream := range probed.Streams {
			if stream.CodecType == "audio" {
				args = append(args, fmt.Sprintf("in=%s,stream=audio,output=%s", source, filepath.Join(outputDir, "drm_audio.mp4")))
				break
			}
		}
	} else {
		args = append(args, fmt.Sprintf("in=%s,stream=audio,output=%s", source, filepath.Join(outputDir, "drm_audio.mp4")))
	}

	for _, track := range tracks {
		lang := strings.TrimSpace(track.Language)
		if lang == "" {
			lang = "und"
		}
		switch track.Kind {
		case "audio":
			args = append(args, fmt.Sprintf("in=%s,stream=audio,language=%s,output=%s", track.Path, lang, filepath.Join(outputDir, fmt.Sprintf("drm_audio_%d.mp4", track.ID))))
		case "subtitle":
			args = append(args, fmt.Sprintf("in=%s,stream=text,language=%s,output=%s", track.Path, lang, filepath.Join(outputDir, fmt.Sprintf("drm_sub_%d.vtt", track.ID))))
		}
	}

	mpdOut := filepath.Join(outputDir, "drm_manifest.mpd")
	hlsOut := filepath.Join(outputDir, "drm_master.m3u8")
	protectionScheme := strings.TrimSpace(os.Getenv("DRM_PROTECTION_SCHEME"))
	if protectionScheme == "" {
		if strings.Contains(strings.ToLower(protectionSystems), "fairplay") {
			protectionScheme = "cbcs"
		} else {
			protectionScheme = "cenc"
		}
	}
	args = append(args,
		"--enable_raw_key_encryption",
		"--keys", fmt.Sprintf("label=:key_id=%s:key=%s", kidHex, keyHex),
		"--protection_scheme", protectionScheme,
		"--protection_systems", protectionSystems,
		"--mpd_output", mpdOut,
		"--hls_master_playlist_output", hlsOut,
	)
	cmd := exec.CommandContext(ctx, packagerBin, args...)
	if out, err := cmd.CombinedOutput(); err != nil {
		sanitizedOut := strings.ReplaceAll(strings.TrimSpace(string(out)), keyHex, "[REDACTED]")
		return nil, fmt.Errorf("shaka packager failed: %w (%s)", err, sanitizedOut)
	}
	return &drmMetadata{
		Protected:         true,
		Manifest:          "drm_master.m3u8",
		DashManifest:      "drm_manifest.mpd",
		KeyID:             kidHex,
		ProtectionSystems: protectionSystems,
		Scheme:            "cenc/cbcs",
		PackagedAt:        time.Now().UTC().Format(time.RFC3339),
	}, nil
}
