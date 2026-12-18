package com.example.real_estate_mobile

import android.graphics.SurfaceTexture
import android.media.MediaCodec
import android.media.MediaCodecInfo
import android.media.MediaExtractor
import android.media.MediaFormat
import android.media.MediaMuxer
import android.opengl.EGL14
import android.opengl.EGLExt
import android.opengl.GLES11Ext
import android.opengl.GLES20
import android.os.Build
import android.os.Handler
import android.os.HandlerThread
import android.view.Surface
import java.io.File
import java.nio.ByteBuffer
import java.nio.ByteOrder
import java.util.concurrent.Semaphore
import java.util.concurrent.TimeUnit
import java.util.concurrent.atomic.AtomicBoolean
import kotlin.math.min

/** Surface-to-surface AVC encoding keeps decoded frames off the Dart heap. */
internal class AqariVideoEncoder {
    fun encode(source: File, output: File, start: Long, end: Long, cancelled: AtomicBoolean,
               progress: (Double) -> Unit) {
        val input = MediaExtractor()
        val audio = MediaExtractor()
        var decoder: MediaCodec? = null
        var encoder: MediaCodec? = null
        var mux: MediaMuxer? = null
        var target: VideoSurface? = null
        var encoderSurface: Surface? = null
        var started = false
        try {
            input.setDataSource(source.path)
            audio.setDataSource(source.path)
            val index = (0 until input.trackCount).first { input.getTrackFormat(it).getString(MediaFormat.KEY_MIME)?.startsWith("video/") == true }
            val audioIndex = (0 until audio.trackCount).firstOrNull { audio.getTrackFormat(it).getString(MediaFormat.KEY_MIME)?.startsWith("audio/") == true }
            val audioFormat = audioIndex?.let(audio::getTrackFormat)
            require(audioFormat == null || audioFormat.getString(MediaFormat.KEY_MIME) == MediaFormat.MIMETYPE_AUDIO_AAC)
            val format = input.getTrackFormat(index)
            val sourceWidth = format.getInteger(MediaFormat.KEY_WIDTH)
            val sourceHeight = format.getInteger(MediaFormat.KEY_HEIGHT)
            require(min(sourceWidth, sourceHeight) in 16..2160 && maxOf(sourceWidth, sourceHeight) <= 3840)
            val rotation = if (format.containsKey(MediaFormat.KEY_ROTATION)) format.getInteger(MediaFormat.KEY_ROTATION) else 0
            format.setInteger(MediaFormat.KEY_ROTATION, 0)
            val landscape = sourceWidth >= sourceHeight
            val factor = min(1.0, min((if (landscape) 1280.0 else 720.0) / sourceWidth,
                (if (landscape) 720.0 else 1280.0) / sourceHeight))
            val width = ((sourceWidth * factor).toInt() / 2 * 2).coerceAtLeast(2)
            val height = ((sourceHeight * factor).toInt() / 2 * 2).coerceAtLeast(2)
            val frames = runCatching { format.getInteger(MediaFormat.KEY_FRAME_RATE) }.getOrDefault(30).coerceIn(1, 30)
            val settings = MediaFormat.createVideoFormat(MediaFormat.MIMETYPE_VIDEO_AVC, width, height).apply {
                setInteger(MediaFormat.KEY_COLOR_FORMAT, MediaCodecInfo.CodecCapabilities.COLOR_FormatSurface)
                setInteger(MediaFormat.KEY_BIT_RATE, 1_500_000)
                setInteger(MediaFormat.KEY_FRAME_RATE, frames)
                setInteger(MediaFormat.KEY_I_FRAME_INTERVAL, 2)
            }
            val out = MediaCodec.createEncoderByType(MediaFormat.MIMETYPE_VIDEO_AVC).also { encoder = it }
            out.configure(settings, null, null, MediaCodec.CONFIGURE_FLAG_ENCODE)
            val destination = out.createInputSurface().also { encoderSurface = it }
            val surface = VideoSurface(destination, width, height).also { target = it }
            val decode = MediaCodec.createDecoderByType(requireNotNull(format.getString(MediaFormat.KEY_MIME))).also { decoder = it }
            decode.configure(format, surface.decoderSurface, null, 0)
            out.start()
            decode.start()
            val writer = MediaMuxer(output.path, MediaMuxer.OutputFormat.MUXER_OUTPUT_MPEG_4).also { mux = it }
            writer.setOrientationHint(rotation)
            input.selectTrack(index)
            input.seekTo(start, MediaExtractor.SEEK_TO_PREVIOUS_SYNC)
            val decoded = MediaCodec.BufferInfo()
            val encoded = MediaCodec.BufferInfo()
            var readDone = false
            var reachedCut = false
            var decodeDone = false
            var encodeDone = false
            var firstTimestamp = -1L
            var lastTimestamp = -1L
            var lastProgress = -1
            var videoTrack = -1
            var audioTrack = -1
            val deadline = System.nanoTime() + TimeUnit.MINUTES.toNanos(3)
            var lastActivity = System.nanoTime()
            while (!encodeDone) {
                check(!cancelled.get())
                val now = System.nanoTime()
                check(now < deadline && now - lastActivity < TimeUnit.SECONDS.toNanos(15))
                if (!readDone) {
                    val slot = decode.dequeueInputBuffer(0)
                    if (slot >= 0) {
                        val sample = input.sampleTime
                        val buffer = requireNotNull(decode.getInputBuffer(slot))
                        buffer.clear()
                        // MP4 samples arrive in decode order. A reference frame beyond the cut
                        // can precede B-frames whose display timestamps belong inside the trim.
                        val atNextSync = reachedCut && sample >= end &&
                            input.sampleFlags and MediaExtractor.SAMPLE_FLAG_SYNC != 0
                        val count = if (sample >= 0 && !atNextSync) input.readSampleData(buffer, 0) else -1
                        if (sample >= end) reachedCut = true
                        readDone = count < 0
                        decode.queueInputBuffer(slot, 0, count.coerceAtLeast(0), sample.coerceAtLeast(0L),
                            if (readDone) MediaCodec.BUFFER_FLAG_END_OF_STREAM else 0)
                        if (!readDone) input.advance()
                        lastActivity = System.nanoTime()
                    }
                }
                if (!decodeDone) {
                    val frame = decode.dequeueOutputBuffer(decoded, 5000)
                    if (frame >= 0) {
                        decodeDone = decoded.flags and MediaCodec.BUFFER_FLAG_END_OF_STREAM != 0
                        val ts = decoded.presentationTimeUs
                        val draw = decoded.size > 0 && ts in start until end &&
                            (lastTimestamp < 0 || ts - lastTimestamp >= 1_000_000L / 31)
                        decode.releaseOutputBuffer(frame, draw)
                        if (draw) {
                            if (firstTimestamp < 0) firstTimestamp = ts
                            surface.draw(ts - firstTimestamp)
                            lastTimestamp = ts
                            val percent = ((ts - start) * 100 / (end - start)).toInt().coerceIn(0, 99)
                            if (percent != lastProgress) { lastProgress = percent; progress(percent / 100.0) }
                        }
                        if (decodeDone) out.signalEndOfInputStream()
                        lastActivity = System.nanoTime()
                    }
                }
                val sample = out.dequeueOutputBuffer(encoded, 5000)
                if (sample == MediaCodec.INFO_OUTPUT_FORMAT_CHANGED) {
                    videoTrack = writer.addTrack(out.outputFormat)
                    if (audioFormat != null) audioTrack = writer.addTrack(audioFormat)
                    writer.start()
                    started = true
                    lastActivity = System.nanoTime()
                } else if (sample >= 0) {
                    if (encoded.size > 0 && encoded.flags and MediaCodec.BUFFER_FLAG_CODEC_CONFIG == 0) {
                        check(started)
                        val data = requireNotNull(out.getOutputBuffer(sample))
                        data.position(encoded.offset)
                        data.limit(encoded.offset + encoded.size)
                        writer.writeSampleData(videoTrack, data, encoded)
                    }
                    encodeDone = encoded.flags and MediaCodec.BUFFER_FLAG_END_OF_STREAM != 0
                    out.releaseOutputBuffer(sample, false)
                    lastActivity = System.nanoTime()
                }
            }
            check(firstTimestamp >= 0 && started)
            if (audioIndex != null) copyAudio(audio, audioIndex, writer, audioTrack, firstTimestamp, end, cancelled)
            writer.stop()
            started = false
            progress(1.0)
        } finally {
            if (started) runCatching { mux?.stop() }
            runCatching { mux?.release() }
            runCatching { decoder?.release() }
            runCatching { target?.close() }
            runCatching { encoderSurface?.release() }
            runCatching { encoder?.release() }
            input.release()
            audio.release()
        }
    }

    private fun copyAudio(input: MediaExtractor, track: Int, writer: MediaMuxer, destination: Int,
                          start: Long, end: Long, cancelled: AtomicBoolean) {
        input.selectTrack(track)
        input.seekTo(start, MediaExtractor.SEEK_TO_PREVIOUS_SYNC)
        val data = ByteBuffer.allocateDirect(256 * 1024)
        val info = MediaCodec.BufferInfo()
        while (input.sampleTime in 0 until end) {
            check(!cancelled.get())
            if (input.sampleTime >= start) {
                if (Build.VERSION.SDK_INT >= 28) check(input.sampleSize in 1..data.capacity().toLong())
                data.clear()
                val size = input.readSampleData(data, 0)
                if (size < 0) break
                info.set(0, size, input.sampleTime - start, 0)
                writer.writeSampleData(destination, data, info)
            }
            if (!input.advance()) break
        }
    }

    private class VideoSurface(output: Surface, private val width: Int, private val height: Int) {
        private val display = EGL14.eglGetDisplay(EGL14.EGL_DEFAULT_DISPLAY)
        private var context = EGL14.EGL_NO_CONTEXT
        private var window = EGL14.EGL_NO_SURFACE
        private val frames = Semaphore(0)
        private var thread: HandlerThread? = null
        private lateinit var texture: SurfaceTexture
        private var name = 0
        private var program = 0
        private val vertices = ByteBuffer.allocateDirect(64).order(ByteOrder.nativeOrder()).asFloatBuffer().apply {
            put(floatArrayOf(-1f,-1f,0f,0f, 1f,-1f,1f,0f, -1f,1f,0f,1f, 1f,1f,1f,1f))
            position(0)
        }
        lateinit var decoderSurface: Surface
            private set

        init {
            try { initialize(output) } catch (error: Exception) {
                close()
                throw error
            }
        }

        private fun initialize(output: Surface) {
            check(EGL14.eglInitialize(display, IntArray(1), 0, IntArray(1), 0))
            val configs = arrayOfNulls<android.opengl.EGLConfig>(1)
            val attributes = intArrayOf(EGL14.EGL_RED_SIZE,8,EGL14.EGL_GREEN_SIZE,8,EGL14.EGL_BLUE_SIZE,8,
                EGL14.EGL_RENDERABLE_TYPE,EGL14.EGL_OPENGL_ES2_BIT,EGL14.EGL_SURFACE_TYPE,EGL14.EGL_WINDOW_BIT,
                0x3142,1,EGL14.EGL_NONE)
            val count = IntArray(1)
            check(EGL14.eglChooseConfig(display, attributes, 0, configs, 0, 1, count, 0) && count[0] > 0)
            context = EGL14.eglCreateContext(display, configs[0], EGL14.EGL_NO_CONTEXT,
                intArrayOf(EGL14.EGL_CONTEXT_CLIENT_VERSION,2,EGL14.EGL_NONE), 0)
            window = EGL14.eglCreateWindowSurface(display, configs[0], output, intArrayOf(EGL14.EGL_NONE), 0)
            check(EGL14.eglMakeCurrent(display, window, window, context))
            val names = IntArray(1)
            GLES20.glGenTextures(1,names,0)
            name = names[0]
            GLES20.glBindTexture(GLES11Ext.GL_TEXTURE_EXTERNAL_OES, name)
            GLES20.glTexParameteri(GLES11Ext.GL_TEXTURE_EXTERNAL_OES,GLES20.GL_TEXTURE_MIN_FILTER,GLES20.GL_LINEAR)
            GLES20.glTexParameteri(GLES11Ext.GL_TEXTURE_EXTERNAL_OES,GLES20.GL_TEXTURE_MAG_FILTER,GLES20.GL_LINEAR)
            GLES20.glTexParameteri(GLES11Ext.GL_TEXTURE_EXTERNAL_OES,GLES20.GL_TEXTURE_WRAP_S,GLES20.GL_CLAMP_TO_EDGE)
            GLES20.glTexParameteri(GLES11Ext.GL_TEXTURE_EXTERNAL_OES,GLES20.GL_TEXTURE_WRAP_T,GLES20.GL_CLAMP_TO_EDGE)
            texture = SurfaceTexture(name)
            val listener = HandlerThread("aqari-video-frames").also { it.start() }
            thread = listener
            texture.setOnFrameAvailableListener({ frames.release() }, Handler(listener.looper))
            decoderSurface = Surface(texture)
            program = GLES20.glCreateProgram()
            val vertex = shader(GLES20.GL_VERTEX_SHADER,
                "attribute vec2 p; attribute vec2 uv; uniform mat4 m; varying vec2 t; void main(){gl_Position=vec4(p,0.,1.);t=(m*vec4(uv,0.,1.)).xy;}")
            val fragment = shader(GLES20.GL_FRAGMENT_SHADER,
                "#extension GL_OES_EGL_image_external : require\nprecision mediump float; varying vec2 t; uniform samplerExternalOES image; void main(){gl_FragColor=texture2D(image,t);}")
            GLES20.glAttachShader(program, vertex); GLES20.glAttachShader(program, fragment); GLES20.glLinkProgram(program)
            val link = IntArray(1)
            GLES20.glGetProgramiv(program, GLES20.GL_LINK_STATUS, link, 0)
            check(link[0] == GLES20.GL_TRUE)
            GLES20.glDeleteShader(vertex); GLES20.glDeleteShader(fragment)
        }

        fun draw(timestampUs: Long) {
            check(frames.tryAcquire(3, TimeUnit.SECONDS))
            texture.updateTexImage()
            val matrix = FloatArray(16)
            texture.getTransformMatrix(matrix)
            GLES20.glViewport(0,0,width,height)
            GLES20.glUseProgram(program)
            GLES20.glUniformMatrix4fv(GLES20.glGetUniformLocation(program,"m"),1,false,matrix,0)
            val position = GLES20.glGetAttribLocation(program,"p")
            val uv = GLES20.glGetAttribLocation(program,"uv")
            vertices.position(0); GLES20.glVertexAttribPointer(position,2,GLES20.GL_FLOAT,false,16,vertices)
            vertices.position(2); GLES20.glVertexAttribPointer(uv,2,GLES20.GL_FLOAT,false,16,vertices)
            GLES20.glEnableVertexAttribArray(position); GLES20.glEnableVertexAttribArray(uv)
            GLES20.glDrawArrays(GLES20.GL_TRIANGLE_STRIP,0,4)
            check(EGLExt.eglPresentationTimeANDROID(display,window,timestampUs*1000))
            check(EGL14.eglSwapBuffers(display,window))
        }

        fun close() {
            if (::decoderSurface.isInitialized) decoderSurface.release()
            if (::texture.isInitialized) texture.release()
            thread?.quitSafely()
            if (program != 0) GLES20.glDeleteProgram(program)
            if (name != 0) GLES20.glDeleteTextures(1, intArrayOf(name), 0)
            EGL14.eglMakeCurrent(display,EGL14.EGL_NO_SURFACE,EGL14.EGL_NO_SURFACE,EGL14.EGL_NO_CONTEXT)
            if (window != EGL14.EGL_NO_SURFACE) EGL14.eglDestroySurface(display,window)
            if (context != EGL14.EGL_NO_CONTEXT) EGL14.eglDestroyContext(display,context)
            EGL14.eglReleaseThread()
            EGL14.eglTerminate(display)
        }

        private fun shader(type: Int, text: String): Int {
            val shader = GLES20.glCreateShader(type)
            GLES20.glShaderSource(shader, text); GLES20.glCompileShader(shader)
            val status = IntArray(1)
            GLES20.glGetShaderiv(shader,GLES20.GL_COMPILE_STATUS,status,0)
            check(status[0] == GLES20.GL_TRUE)
            return shader
        }
    }
}
