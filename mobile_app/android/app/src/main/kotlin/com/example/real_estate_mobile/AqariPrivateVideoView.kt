package com.example.real_estate_mobile

import android.content.Context
import android.graphics.Color
import android.media.MediaDataSource
import android.media.MediaPlayer
import android.os.Handler
import android.os.HandlerThread
import android.os.Looper
import android.view.Gravity
import android.view.SurfaceHolder
import android.view.SurfaceView
import android.view.View
import android.widget.FrameLayout
import android.widget.ImageButton
import android.widget.MediaController
import android.widget.TextView
import io.flutter.plugin.common.BinaryMessenger
import io.flutter.plugin.common.MethodChannel
import io.flutter.plugin.platform.PlatformView
import java.io.IOException
import java.util.concurrent.CompletableFuture
import java.util.concurrent.TimeUnit
import java.util.concurrent.atomic.AtomicBoolean
import java.util.concurrent.atomic.AtomicLong
import java.util.concurrent.atomic.AtomicReference

// MediaDataSource is available from API 23. Native playback never sees a URL,
// gateway credential, Laravel bearer, or a file containing the private clip.
private class PrivateVideoSource(messenger: BinaryMessenger, id: Long, private val length: Long) : MediaDataSource() {
    private val channel = MethodChannel(messenger, "aqari/private-video/$id")
    private val main = Handler(Looper.getMainLooper())
    private val closed = AtomicBoolean()
    private val sequence = AtomicLong()
    private val waiting = AtomicReference<CompletableFuture<ByteArray>?>()
    private var start = -1L
    private var window = ByteArray(0)

    override fun getSize(): Long = length

    @Synchronized
    override fun readAt(position: Long, buffer: ByteArray, offset: Int, size: Int): Int {
        if (closed.get() || position < 0) throw IOException("Private video unavailable")
        if (size == 0) return 0
        if (position >= length) return -1
        if (position < start || position >= start + window.size) {
            val requested = minOf(512L * 1024, length - position).toInt()
            val request = sequence.incrementAndGet()
            val reply = CompletableFuture<ByteArray>()
            waiting.set(reply)
            main.post {
                if (closed.get()) reply.cancel(false)
                else channel.invokeMethod("read", mapOf("request" to request, "offset" to position,
                    "length" to requested), object : MethodChannel.Result {
                    override fun success(result: Any?) {
                        val bytes = result as? ByteArray
                        if (bytes != null && bytes.size == requested) reply.complete(bytes)
                        else reply.completeExceptionally(IOException("Invalid video range"))
                    }
                    override fun error(code: String, message: String?, details: Any?) { reply.cancel(false) }
                    override fun notImplemented() { reply.cancel(false) }
                })
            }
            try {
                window = reply.get(24, TimeUnit.SECONDS)
                start = position
            } catch (_: Exception) {
                main.post { channel.invokeMethod("cancel", mapOf("request" to request)) }
                throw IOException("Private video range unavailable")
            } finally {
                waiting.compareAndSet(reply, null)
            }
        }
        if (closed.get()) throw IOException("Private video unavailable")
        val index = (position - start).toInt()
        val count = minOf(size, window.size - index)
        window.copyInto(buffer, offset, index, index + count)
        return count
    }

    override fun close() {
        if (!closed.compareAndSet(false, true)) return
        waiting.getAndSet(null)?.cancel(false)
        main.post { channel.invokeMethod("close", null) }
    }
}

internal class AqariPrivateVideoView(context: Context, messenger: BinaryMessenger, id: Long, length: Long) :
    PlatformView, SurfaceHolder.Callback, MediaController.MediaPlayerControl {
    private val main = Handler(Looper.getMainLooper())
    private val thread = HandlerThread("aqari-private-video").apply { start() }
    private val worker = Handler(thread.looper)
    private val source = PrivateVideoSource(messenger, id, length)
    private val surface = SurfaceView(context)
    private val frame = FrameLayout(context)
    private val controls = MediaController(context)
    private val audio = ImageButton(context)
    private val failure = TextView(context)
    private var player: MediaPlayer? = null // Accessed on the playback thread.
    @Volatile private var disposed = false
    @Volatile private var durationMs = 0
    @Volatile private var positionMs = 0
    @Volatile private var playing = false
    private var muted = false
    private var videoWidth = 0
    private var videoHeight = 0

    init {
        frame.setBackgroundColor(Color.BLACK)
        frame.addView(surface, FrameLayout.LayoutParams(-1, -1, Gravity.CENTER))
        frame.addOnLayoutChangeListener { _, _, _, _, _, _, _, _, _ -> fitSurface() }
        surface.holder.addCallback(this)
        controls.setMediaPlayer(this)
        controls.setAnchorView(frame)
        frame.setOnClickListener { if (durationMs > 0) controls.show() }
        val edge = (44 * context.resources.displayMetrics.density).toInt()
        frame.addView(audio, FrameLayout.LayoutParams(edge, edge, Gravity.TOP or Gravity.END))
        audio.isEnabled = false
        soundIcon()
        audio.setOnClickListener {
            muted = !muted
            val level = if (muted) 0f else 1f
            worker.post { player?.setVolume(level, level) }
            soundIcon()
        }
        failure.text = "تعذر تشغيل الفيديو. أغلق المعاينة وأعد المحاولة."
        failure.gravity = Gravity.CENTER
        failure.setBackgroundColor(Color.BLACK)
        failure.setTextColor(Color.WHITE)
        failure.visibility = View.GONE
        frame.addView(failure, FrameLayout.LayoutParams(-1, -1))
    }

    private fun soundIcon() {
        audio.setImageResource(if (muted) android.R.drawable.ic_lock_silent_mode else android.R.drawable.ic_lock_silent_mode_off)
        audio.contentDescription = if (muted) "شغّل الصوت" else "اكتم الصوت"
    }

    private fun fitSurface() {
        if (videoWidth <= 0 || videoHeight <= 0 || frame.width <= 0 || frame.height <= 0) return
        val scale = minOf(frame.width.toDouble() / videoWidth, frame.height.toDouble() / videoHeight)
        val width = (scale * videoWidth).toInt()
        val height = (scale * videoHeight).toInt()
        val params = surface.layoutParams
        if (params.width != width || params.height != height) {
            surface.layoutParams = FrameLayout.LayoutParams(width, height, Gravity.CENTER)
        }
    }

    override fun surfaceCreated(holder: SurfaceHolder) {
        worker.post {
            if (disposed) return@post
            try {
                val existing = player
                if (existing != null) { existing.setDisplay(holder); return@post }
                val next = MediaPlayer()
                player = next
                next.setDisplay(holder)
                next.setOnErrorListener { _, _, _ -> fail(); true }
                next.setOnPreparedListener {
                    if (!disposed) {
                        durationMs = it.duration
                        it.start()
                        updatePosition.run()
                        main.post { if (!disposed) audio.isEnabled = true }
                    }
                }
                next.setOnVideoSizeChangedListener { _, width, height -> main.post {
                    videoWidth = width; videoHeight = height; fitSurface()
                } }
                next.setDataSource(source)
                next.prepareAsync()
            } catch (_: Exception) { fail() }
        }
    }

    override fun surfaceChanged(holder: SurfaceHolder, format: Int, width: Int, height: Int) = Unit
    override fun surfaceDestroyed(holder: SurfaceHolder) { worker.post { player?.setDisplay(null) } }

    private val updatePosition = object : Runnable {
        override fun run() {
            val current = player ?: return
            if (disposed) return
            runCatching { positionMs = current.currentPosition; playing = current.isPlaying }
            worker.postDelayed(this, 300)
        }
    }

    private fun fail() {
        source.close()
        worker.removeCallbacks(updatePosition)
        playing = false
        durationMs = 0
        main.post { if (!disposed) { controls.hide(); audio.isEnabled = false; failure.visibility = View.VISIBLE } }
    }

    override fun start() { worker.post { if (durationMs > 0) player?.start() } }
    override fun pause() { worker.post { if (durationMs > 0) player?.pause() } }
    override fun seekTo(pos: Int) { worker.post { if (durationMs > 0) player?.seekTo(pos) } }
    override fun getDuration(): Int = durationMs
    override fun getCurrentPosition(): Int = positionMs
    override fun isPlaying(): Boolean = playing
    override fun getBufferPercentage(): Int = 0
    override fun canPause(): Boolean = true
    override fun canSeekBackward(): Boolean = true
    override fun canSeekForward(): Boolean = true
    override fun getAudioSessionId(): Int = 0
    override fun getView(): View = frame

    override fun dispose() {
        disposed = true
        source.close()
        controls.hide()
        surface.holder.removeCallback(this)
        frame.removeAllViews()
        worker.removeCallbacks(updatePosition)
        worker.post {
            try { player?.release() } finally { player = null; thread.quitSafely() }
        }
    }
}
