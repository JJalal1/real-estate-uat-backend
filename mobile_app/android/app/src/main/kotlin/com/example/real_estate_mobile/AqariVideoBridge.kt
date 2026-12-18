package com.example.real_estate_mobile

import android.app.Activity
import android.content.Intent
import android.media.MediaMetadataRetriever
import android.media.MediaPlayer
import android.net.Uri
import android.provider.MediaStore
import android.view.Gravity
import android.view.View
import android.widget.FrameLayout
import android.widget.ImageButton
import android.widget.MediaController
import android.widget.TextView
import android.widget.VideoView
import io.flutter.plugin.common.BinaryMessenger
import io.flutter.plugin.common.MethodChannel
import io.flutter.plugin.common.StandardMessageCodec
import io.flutter.plugin.platform.PlatformView
import io.flutter.plugin.platform.PlatformViewFactory
import java.io.File
import java.util.UUID
import java.util.concurrent.ConcurrentHashMap
import java.util.concurrent.Executors
import java.util.concurrent.atomic.AtomicBoolean

class AqariVideoBridge(private val activity: Activity, messenger: BinaryMessenger) {
    private val channel = MethodChannel(messenger, "real_estate/video")
    private val work = Executors.newSingleThreadExecutor()
    private var waiting: MethodChannel.Result? = null
    private var encodeCancelled: AtomicBoolean? = null
    private var encodingActor = 0L
    private var waitingActor = 0L
    private fun directory(actor: Long) = File(activity.noBackupFilesDir, "aqari-video/$actor")

    init {
        channel.setMethodCallHandler { call, result ->
            val actor = call.argument<Number>("actor")?.toLong() ?: 0
            if (call.method != "cancelPrepare" && actor <= 0) {
                result.error("VIDEO_ACCOUNT_REQUIRED", null, null)
                return@setMethodCallHandler
            }
            if (actor in erasedActors && call.method in writableMethods) {
                result.error("VIDEO_ACCOUNT_REQUIRED", null, null)
                return@setMethodCallHandler
            }
            val root = directory(actor)
            when (call.method) {
                "pickVideo", "recordVideo" -> pick(actor, call.method == "recordVideo", call.argument<Int>("seconds") ?: 90, result)
                "prepareVideo" -> {
                    if (encodeCancelled != null) {
                        result.error("VIDEO_BUSY", null, null)
                        return@setMethodCallHandler
                    }
                    val source = ownFile(call.argument<String>("path"), root)
                    val start = call.argument<Int>("start_ms") ?: 0
                    val end = call.argument<Int>("end_ms") ?: 0
                    val maxBytes = (call.argument<Number>("max_bytes")?.toLong() ?: DEFAULT_UPLOAD_LIMIT)
                        .coerceIn(1L, IMPORT_LIMIT)
                    if (source == null || start < 0 || end <= start || end - start > 120000) {
                        result.error("VIDEO_INPUT", null, null)
                        return@setMethodCallHandler
                    }
                    val cancelled = AtomicBoolean(false)
                    encodeCancelled = cancelled
                    encodingActor = actor
                    work.execute {
                        val output = File(root, "${UUID.randomUUID()}.mp4")
                        val temporary = File(root, output.name + ".partial")
                        val response = runCatching {
                            check(actor !in erasedActors && !cancelled.get())
                            val occupied = usedSpace(root)
                            check(occupied + maxBytes <= DIRECTORY_LIMIT && root.usableSpace >= 80L * MIB)
                            AqariVideoEncoder().encode(source, temporary, start.toLong() * 1000, end.toLong() * 1000,
                                cancelled) { progress ->
                                activity.runOnUiThread {
                                    if (encodeCancelled === cancelled) channel.invokeMethod("progress", progress)
                                }
                            }
                            check(actor !in erasedActors && !cancelled.get())
                            check(temporary.length() <= maxBytes && temporary.renameTo(output))
                            facts(output, "video/mp4")
                        }
                        if (response.isFailure) output.delete()
                        temporary.delete()
                        activity.runOnUiThread {
                            if (encodeCancelled === cancelled) {
                                encodeCancelled = null
                                encodingActor = 0
                            }
                            if (actor in erasedActors) result.success(null)
                            else response.fold(result::success, { result.error("VIDEO_PREPARE_FAILED", null, null) })
                        }
                    }
                }
                "cancelPrepare" -> { encodeCancelled?.set(true); result.success(null) }
                "deleteVideo" -> {
                    val file = ownFile(call.argument<String>("path"), root)
                    work.execute {
                        file?.delete()
                        activity.runOnUiThread { result.success(null) }
                    }
                }
                "eraseVideoDrafts" -> {
                    // Fence an OS picker callback or encoder completion that arrives after erasure.
                    erasedActors.add(actor)
                    if (encodingActor == actor) encodeCancelled?.set(true)
                    work.execute {
                        val deleted = root.deleteRecursively()
                        activity.runOnUiThread {
                            if (deleted) result.success(null)
                            else result.error("VIDEO_LOCAL_ERASURE_FAILED", null, null)
                        }
                    }
                }
                else -> result.notImplemented()
            }
        }
    }

    private fun ownFile(value: String?, root: File): File? {
        if (value == null) return null
        return runCatching { File(value).canonicalFile }.getOrNull()
            ?.takeIf { it.parentFile == root.canonicalFile && it.isFile }
    }

    @Suppress("DEPRECATION")
    private fun pick(actor: Long, record: Boolean, seconds: Int, result: MethodChannel.Result) {
        if (waiting != null) { result.error("VIDEO_BUSY", null, null); return }
        waiting = result
        waitingActor = actor
        try {
            val intent = if (record) Intent(MediaStore.ACTION_VIDEO_CAPTURE).apply {
                putExtra(MediaStore.EXTRA_DURATION_LIMIT, seconds.coerceIn(1, 120))
                putExtra(MediaStore.EXTRA_VIDEO_QUALITY, 1)
            } else Intent(Intent.ACTION_OPEN_DOCUMENT).apply {
                addCategory(Intent.CATEGORY_OPENABLE)
                type = "video/*"
            }
            activity.startActivityForResult(intent, REQUEST)
        } catch (_: Exception) {
            waiting = null
            result.error("VIDEO_PICKER_UNAVAILABLE", null, null)
        }
    }

    fun onActivityResult(code: Int, resultCode: Int, data: Intent?): Boolean {
        if (code != REQUEST) return false
        val result = waiting ?: return true
        val actor = waitingActor
        val root = directory(actor)
        waiting = null
        waitingActor = 0
        val uri = data?.data
        if (resultCode != Activity.RESULT_OK || uri == null || actor in erasedActors) {
            result.success(null)
            return true
        }
        if (uri.scheme != "content") {
            result.error("VIDEO_FILE_UNAVAILABLE", null, null)
            return true
        }
        work.execute {
            val file = File(root, "${UUID.randomUUID()}.clip")
            val outcome = runCatching {
                check(actor !in erasedActors && (root.isDirectory || root.mkdirs()))
                val content = activity.contentResolver
                val mime = content.getType(uri).takeIf { it in SUPPORTED } ?: "video/mp4"
                val budget = minOf(IMPORT_LIMIT, DIRECTORY_LIMIT - usedSpace(root, pruneExpired = true))
                check(budget > 0)
                val input = requireNotNull(content.openInputStream(uri))
                var total = 0L
                input.use { source ->
                    file.outputStream().use { target ->
                        val buffer = ByteArray(64 * 1024)
                        while (true) {
                            val size = source.read(buffer)
                            if (size < 0) break
                            total += size
                            check(size > 0 && actor !in erasedActors && total <= budget
                                && root.usableSpace >= 32L * MIB + size)
                            target.write(buffer, 0, size)
                        }
                    }
                }
                check(actor !in erasedActors)
                facts(file, mime)
            }
            if (outcome.isFailure) file.delete()
            activity.runOnUiThread {
                if (actor in erasedActors) result.success(null)
                else outcome.fold(result::success, { result.error("VIDEO_FILE_UNAVAILABLE", null, null) })
            }
        }
        return true
    }

    fun dispose() {
        waiting?.success(null)
        waiting = null
        encodeCancelled?.set(true)
        channel.setMethodCallHandler(null)
        work.shutdown()
    }

    private fun usedSpace(root: File, pruneExpired: Boolean = false): Long {
        val files = root.listFiles().orEmpty()
        val now = System.currentTimeMillis()
        for (file in files) {
            if (file.name.endsWith(".partial") || (pruneExpired && now - file.lastModified() > 9L * 86400000)) {
                file.delete()
            }
        }
        return files.sumOf { it.length() }
    }

    private fun facts(file: File, mime: String): Map<String, Any> {
        val reader = MediaMetadataRetriever()
        try {
            reader.setDataSource(file.path)
            val duration = reader.extractMetadata(MediaMetadataRetriever.METADATA_KEY_DURATION)?.toIntOrNull() ?: 0
            val width = reader.extractMetadata(MediaMetadataRetriever.METADATA_KEY_VIDEO_WIDTH)?.toIntOrNull() ?: 0
            val height = reader.extractMetadata(MediaMetadataRetriever.METADATA_KEY_VIDEO_HEIGHT)?.toIntOrNull() ?: 0
            require(duration > 0 && width > 0 && height > 0 && file.length() > 0)
            return mapOf("path" to file.path, "bytes" to file.length(), "duration_ms" to duration,
                "mime" to mime, "width" to width, "height" to height)
        } finally { reader.release() }
    }

    private companion object {
        const val REQUEST = 7431
        const val MIB = 1024L * 1024L
        const val IMPORT_LIMIT = 200L * MIB
        const val DIRECTORY_LIMIT = 300L * MIB
        const val DEFAULT_UPLOAD_LIMIT = 50L * MIB
        val writableMethods = setOf("pickVideo", "recordVideo", "prepareVideo")
        val erasedActors = ConcurrentHashMap.newKeySet<Long>()
        val SUPPORTED = setOf("video/mp4", "video/quicktime", "video/webm")
    }
}

class AqariVideoViewFactory(private val messenger: BinaryMessenger) : PlatformViewFactory(StandardMessageCodec.INSTANCE) {
    override fun create(context: android.content.Context, viewId: Int, args: Any?): PlatformView {
        val data = args as? Map<*, *>
        val stream = (data?.get("privateStream") as? Number)?.toLong()
        val size = (data?.get("streamSize") as? Number)?.toLong()
        if (stream != null && stream > 0 && size != null && size > 0) {
            return AqariPrivateVideoView(context, messenger, stream, size)
        }
        val actor = (data?.get("actor") as? Number)?.toLong()?.takeIf { it > 0 }
        val localRoot = actor?.let { File(context.noBackupFilesDir, "aqari-video/$it").canonicalFile }
        val local = (data?.get("localPath") as? String)?.let { runCatching { File(it).canonicalFile }.getOrNull() }
        val uri = Uri.parse(data?.get("url") as? String ?: "")
        val origin = Uri.parse(data?.get("apiOrigin") as? String ?: "")
        val urlValid = uri.scheme == "https" && uri.host == origin.host && uri.port == origin.port &&
            uri.encodedQuery == null && uri.fragment == null && uri.userInfo.isNullOrEmpty() &&
            Regex("^/api/(listing-videos/[a-fA-F0-9-]{36}|admin/workspace/tasks/[0-9]+/reports/[0-9]+/listing/video)/(economy|standard)$").matches(uri.path.orEmpty())
        val bearer = (data?.get("headers") as? Map<*, *>)?.get("Authorization") as? String
        val headers = if (bearer != null && bearer.startsWith("Bearer ") &&
            bearer.length <= 2048 && bearer.all { it.code in 32..126 }) mapOf(
            "Authorization" to bearer, "android-allow-cross-domain-redirect" to "0") else null
        return object : PlatformView {
            val frame = FrameLayout(context)
            val video = VideoView(context)
            val controls = MediaController(context)
            val audioButton = ImageButton(context)
            val failure = TextView(context)
            private var disposed = false
            var player: MediaPlayer? = null
            var muted = false
            init {
                frame.addView(video, FrameLayout.LayoutParams(-1, -1))
                val buttonSize = (44 * context.resources.displayMetrics.density).toInt()
                frame.addView(audioButton, FrameLayout.LayoutParams(buttonSize, buttonSize,
                    Gravity.TOP or Gravity.END))
                audioButton.setImageResource(android.R.drawable.ic_lock_silent_mode_off)
                audioButton.contentDescription = "اكتم الصوت"
                audioButton.isEnabled = false
                audioButton.setOnClickListener {
                    muted = !muted
                    applyAudio()
                }
                failure.text = "تعذر تشغيل الفيديو. أغلق المعاينة وأعد المحاولة."
                failure.gravity = Gravity.CENTER
                failure.setBackgroundColor(android.graphics.Color.BLACK)
                failure.setTextColor(android.graphics.Color.WHITE)
                failure.visibility = View.GONE
                frame.addView(failure, FrameLayout.LayoutParams(-1, -1))
                video.setMediaController(controls)
                video.setOnErrorListener { _, _, _ ->
                    showFailure()
                    true
                }
                video.setOnPreparedListener { prepared ->
                    if (disposed) return@setOnPreparedListener
                    player = prepared
                    audioButton.isEnabled = true
                    applyAudio()
                    video.start()
                }
                when {
                    local != null && local.parentFile == localRoot && local.isFile -> video.setVideoPath(local.path)
                    urlValid && (bearer == null || headers != null) -> video.setVideoURI(uri, headers)
                    else -> showFailure()
                }
            }

            private fun showFailure() {
                if (disposed) return
                controls.hide()
                audioButton.isEnabled = false
                player = null
                video.stopPlayback()
                failure.visibility = View.VISIBLE
            }

            private fun applyAudio() {
                val volume = if (muted) 0f else 1f
                player?.setVolume(volume, volume)
                audioButton.setImageResource(if (muted) android.R.drawable.ic_lock_silent_mode
                    else android.R.drawable.ic_lock_silent_mode_off)
                audioButton.contentDescription = if (muted) "شغّل الصوت" else "اكتم الصوت"
            }
            override fun getView(): View = frame
            override fun dispose() {
                disposed = true
                controls.hide()
                video.setOnErrorListener(null)
                video.setOnPreparedListener(null)
                audioButton.setOnClickListener(null)
                player = null
                video.stopPlayback()
                video.setMediaController(null)
                frame.removeAllViews()
            }
        }
    }
}
