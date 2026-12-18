package com.example.real_estate_mobile

import android.content.Context
import android.content.pm.PackageManager
import android.os.Build
import android.os.Bundle
import com.google.android.gms.tasks.Task
import com.google.firebase.FirebaseApp
import io.flutter.plugin.common.BinaryMessenger
import io.flutter.plugin.common.MethodChannel
import java.security.MessageDigest

/**
 * Optional Firebase SDKs are enabled by Codex's build profile. Reflection is
 * limited to this adapter so Messaging-only builds can load it too.
 */
internal object FirebaseSignalsBridge {
    private const val analytics = "com.google.firebase.analytics.FirebaseAnalytics"
    private const val performance = "com.google.firebase.perf.FirebasePerformance"
    private const val crashlytics = "com.google.firebase.crashlytics.FirebaseCrashlytics"
    private const val appCheck = "com.google.firebase.appcheck.FirebaseAppCheck"
    private const val smoke = "aqer_uat_smoke"
    private val traces = setOf("aqer_startup", "aqer_notification_inbox",
        "aqer_notification_opened", "aqer_availability_update", smoke)
    private val errors = setOf("aqer_framework_failure", "aqer_platform_failure", smoke)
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
                if (call.method == "appCheckDebugConfig") {
                    result.success(debugConfiguration(context))
                    return@setMethodCallHandler
                }
                if (!flag(context, "aqer_firebase_diagnostics")) {
                    result.success(null)
                    return@setMethodCallHandler
                }
                PushFirebase.initialize(context)
                val signal = call.argument<String>("signal").orEmpty()
                val recorded = when (call.method) {
                    "event" -> if (signal in setOf("aqer_notification_opened", smoke)) {
                        val client = Class.forName(analytics).getMethod("getInstance", Context::class.java).invoke(null, context)
                        client.javaClass.getMethod("setAnalyticsCollectionEnabled", Boolean::class.javaPrimitiveType)
                            .invoke(client, true)
                        client.javaClass.getMethod("logEvent", String::class.java, Bundle::class.java)
                            .invoke(client, signal, Bundle())
                        true
                    } else false
                    "trace" -> signal in traces && recordTrace(signal, call.argument<Int>("milliseconds") ?: -1)
                    "error" -> if (signal in errors) {
                        val client = instance(crashlytics)
                        client.javaClass.getMethod("setCrashlyticsCollectionEnabled", Boolean::class.javaPrimitiveType)
                            .invoke(client, true)
                        val error = IllegalStateException(signal)
                        if (signal == smoke) {
                            error.stackTrace = arrayOf(StackTraceElement(
                                "FirebaseSignalsBridge", "acceptanceSmoke", "FirebaseSignalsBridge.kt", 1
                            ))
                        }
                        client.javaClass.getMethod("recordException", Throwable::class.java).invoke(client, error)
                        true
                    } else false
                    else -> {
                        result.notImplemented()
                        return@setMethodCallHandler
                    }
                }
                result.success(recorded)
            } catch (_: Exception) {
                // SDK absent or a disabled/mismatched Firebase app. Never report a token here.
                result.success(null)
            }
        }
    }

    private fun recordTrace(signal: String, milliseconds: Int): Boolean {
        if (milliseconds !in 0..120000) return false
        val client = instance(performance)
        client.javaClass.getMethod("setPerformanceCollectionEnabled", Boolean::class.javaPrimitiveType).invoke(client, true)
        val trace = client.javaClass.getMethod("newTrace", String::class.java).invoke(client, signal)
        trace.javaClass.getMethod("start").invoke(trace)
        trace.javaClass.getMethod("putMetric", String::class.java, Long::class.javaPrimitiveType)
            .invoke(trace, "elapsed_ms", milliseconds.toLong())
        trace.javaClass.getMethod("stop").invoke(trace)
        return true
    }

    @Suppress("DEPRECATION")
    private fun debugConfiguration(context: Context): Map<String, String>? {
        val options = FirebaseApp.getInstance().options
        if (options.applicationId != BuildConfig.AQER_FIREBASE_APP_ID) return null
        val packageName = context.packageName
        val pm = context.packageManager
        val signers = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.P) {
            pm.getPackageInfo(packageName, PackageManager.GET_SIGNING_CERTIFICATES)
                .signingInfo?.apkContentsSigners
        } else {
            pm.getPackageInfo(packageName, PackageManager.GET_SIGNATURES).signatures
        }
        val signer = signers?.singleOrNull() ?: return null
        val digest = MessageDigest.getInstance("SHA-1").digest(signer.toByteArray())
        return mapOf(
            "projectId" to (options.projectId ?: return null),
            "appId" to options.applicationId,
            "apiKey" to (options.apiKey ?: return null),
            "androidPackage" to packageName,
            "androidCert" to digest.joinToString("") { "%02X".format(it.toInt() and 0xff) }
        )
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
