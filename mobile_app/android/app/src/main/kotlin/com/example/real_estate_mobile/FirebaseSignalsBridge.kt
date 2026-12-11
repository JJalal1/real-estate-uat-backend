package com.example.real_estate_mobile

import android.content.Context
import android.content.pm.PackageManager
import android.os.Bundle
import com.google.android.gms.tasks.Task
import io.flutter.plugin.common.BinaryMessenger
import io.flutter.plugin.common.MethodChannel

/**
 * Optional Firebase SDKs are enabled by Codex's build profile. Reflection is
 * limited to this adapter so the existing API-23 Messaging-only build works.
 */
internal object FirebaseSignalsBridge {
    private const val analytics = "com.google.firebase.analytics.FirebaseAnalytics"
    private const val performance = "com.google.firebase.perf.FirebasePerformance"
    private const val crashlytics = "com.google.firebase.crashlytics.FirebaseCrashlytics"
    private const val appCheck = "com.google.firebase.appcheck.FirebaseAppCheck"
    private val traces = setOf("aqer_startup", "aqer_notification_inbox",
        "aqer_notification_opened", "aqer_availability_update")
    private val errors = setOf("aqer_framework_failure", "aqer_platform_failure")
    private var installedProvider = false

    fun attach(context: Context, messenger: BinaryMessenger) {
        MethodChannel(messenger, "real_estate/firebase_signals").setMethodCallHandler { call, result ->
            try {
                if (!PushFirebase.configured()) {
                    result.success(null)
                    return@setMethodCallHandler
                }
                if (call.method == "appCheckToken") {
                    proof(context, result)
                    return@setMethodCallHandler
                }
                if (!flag(context, "aqer_firebase_diagnostics")) {
                    result.success(null)
                    return@setMethodCallHandler
                }
                PushFirebase.initialize(context)
                val signal = call.argument<String>("signal").orEmpty()
                when (call.method) {
                    "event" -> if (signal == "aqer_notification_opened") {
                        val client = Class.forName(analytics).getMethod("getInstance", Context::class.java).invoke(null, context)
                        client.javaClass.getMethod("setAnalyticsCollectionEnabled", Boolean::class.javaPrimitiveType)
                            .invoke(client, true)
                        client.javaClass.getMethod("logEvent", String::class.java, Bundle::class.java)
                            .invoke(client, signal, Bundle())
                    }
                    "trace" -> if (signal in traces) recordTrace(signal, call.argument<Int>("milliseconds") ?: -1)
                    "error" -> if (signal in errors) {
                        val client = instance(crashlytics)
                        client.javaClass.getMethod("setCrashlyticsCollectionEnabled", Boolean::class.javaPrimitiveType)
                            .invoke(client, true)
                        client.javaClass.getMethod("recordException", Throwable::class.java)
                            .invoke(client, IllegalStateException(signal))
                    }
                    else -> {
                        result.notImplemented()
                        return@setMethodCallHandler
                    }
                }
                result.success(null)
            } catch (_: Exception) {
                // SDK absent or a disabled/mismatched Firebase app. Never report a token here.
                result.success(null)
            }
        }
    }

    private fun recordTrace(signal: String, milliseconds: Int) {
        if (milliseconds !in 0..120000) return
        val client = instance(performance)
        client.javaClass.getMethod("setPerformanceCollectionEnabled", Boolean::class.javaPrimitiveType).invoke(client, true)
        val trace = client.javaClass.getMethod("newTrace", String::class.java).invoke(client, signal)
        trace.javaClass.getMethod("start").invoke(trace)
        trace.javaClass.getMethod("putMetric", String::class.java, Long::class.javaPrimitiveType)
            .invoke(trace, "elapsed_ms", milliseconds.toLong())
        trace.javaClass.getMethod("stop").invoke(trace)
    }

    private fun proof(context: Context, result: MethodChannel.Result) {
        if (!flag(context, "aqer_firebase_app_check")) {
            result.success(null)
            return
        }
        PushFirebase.initialize(context)
        val client = instance(appCheck)
        if (!installedProvider) {
            val factory = instance("com.google.firebase.appcheck.playintegrity.PlayIntegrityAppCheckProviderFactory")
            val provider = Class.forName("com.google.firebase.appcheck.AppCheckProviderFactory")
            client.javaClass.getMethod("installAppCheckProviderFactory", provider).invoke(client, factory)
            installedProvider = true
        }
        val task = client.javaClass.getMethod("getAppCheckToken", Boolean::class.javaPrimitiveType)
            .invoke(client, false) as Task<*>
        task.addOnCompleteListener { finished ->
            val value = if (finished.isSuccessful) finished.result else null
            val token = runCatching { value?.javaClass?.getMethod("getToken")?.invoke(value) as? String }.getOrNull()
            result.success(token)
        }
    }

    private fun instance(name: String): Any = checkNotNull(Class.forName(name).getMethod("getInstance").invoke(null))

    @Suppress("DEPRECATION")
    private fun flag(context: Context, name: String): Boolean =
        context.packageManager.getApplicationInfo(context.packageName, PackageManager.GET_META_DATA).metaData
            ?.getBoolean(name, false) == true
}
