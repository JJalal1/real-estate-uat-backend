package com.example.real_estate_mobile

import android.app.KeyguardManager
import android.content.Context
import android.content.pm.PackageManager
import android.os.Build
import androidx.credentials.ClearCredentialStateRequest
import androidx.credentials.CreateRestoreCredentialRequest
import androidx.credentials.CreateRestoreCredentialResponse
import androidx.credentials.CredentialManager
import androidx.credentials.GetCredentialRequest
import androidx.credentials.GetRestoreCredentialOption
import androidx.credentials.RestoreCredential
import androidx.credentials.exceptions.restorecredential.E2eeUnavailableException
import io.flutter.plugin.common.BinaryMessenger
import io.flutter.plugin.common.MethodChannel
import java.io.File
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancel
import kotlinx.coroutines.launch
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
import kotlinx.coroutines.withTimeoutOrNull

internal class AqariRestoreCredentials(context: Context, messenger: BinaryMessenger) {
    private val application = context.applicationContext
    private val channel = MethodChannel(messenger, "real_estate/android_restore")
    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.Main.immediate)
    private val operations = Mutex()
    private var revision = 0L
    private val credentials by lazy { CredentialManager.create(application) }
    private val synced by lazy { File(application.noBackupFilesDir, "aqari_restore_synced") }
    private val signedOut by lazy { File(application.noBackupFilesDir, "aqari_restore_signed_out") }
    private val pendingClear by lazy { File(application.noBackupFilesDir, "aqari_restore_pending_clear") }
    private val activeRevocation by lazy { File(application.noBackupFilesDir, "aqari_restore_revocation") }
    private val pendingRevocations by lazy { File(application.noBackupFilesDir, "aqari_restore_revocations") }
    private val revocationPattern = Regex("[a-f0-9]{64}\\.[a-f0-9]{64}")

    init {
        channel.setMethodCallHandler { call, result ->
            when (call.method) {
                "canEnroll" -> result.success(eligible())
                "canRestore" -> {
                    if (supported() && pendingClear.exists()) {
                        // Retry a provider clear interrupted by shutdown or an unavailable provider.
                        scope.launch { withTimeoutOrNull(12_000L) { operations.withLock { clearProvider() } } }
                    }
                    result.success(eligible() && !signedOut.exists() && !synced.exists())
                }
                "create" -> perform(result) {
                    val options = call.argument<String>("options")
                    if (!eligible() || options.isNullOrEmpty()) null else create(options)
                }
                "get" -> perform(result) {
                    val options = call.argument<String>("options")
                    if (!eligible() || signedOut.exists() || synced.exists() || options.isNullOrEmpty()) null
                    else get(options)
                }
                "markSynced" -> perform(result) {
                    val proof = call.argument<String>("revocation")
                        ?.takeIf(revocationPattern::matches) ?: return@perform false
                    val previous = readRevocation(activeRevocation)
                    if (previous != null && previous != proof) queueRevocation(previous)
                    activeRevocation.writeText(proof)
                    synced.createNewFile()
                    signedOut.delete()
                    true
                }
                "queueRevocation" -> perform(result) {
                    call.argument<String>("revocation")?.takeIf(revocationPattern::matches)?.let(::queueRevocation)
                }
                "pendingRevocations" -> perform(result) {
                    pendingRevocations.listFiles().orEmpty().mapNotNull(::readRevocation).take(8)
                }
                "confirmRevocation" -> perform(result) {
                    val proof = call.argument<String>("revocation")?.takeIf(revocationPattern::matches)
                    if (proof != null) {
                        val file = File(pendingRevocations, proof.substringBefore('.'))
                        if (readRevocation(file) == proof) file.delete()
                    }
                    true
                }
                "clear" -> {
                    revision++
                    // Keep the local sign-out decision even if the provider is temporarily offline.
                    try {
                        signedOut.createNewFile()
                        pendingClear.createNewFile()
                        synced.delete()
                        val proof = readRevocation(activeRevocation)
                        if (proof != null) {
                            queueRevocation(proof)
                            activeRevocation.delete()
                        }
                    } catch (_: Exception) {
                        // Continue with clearing the credential provider on this device.
                    }
                    perform(result) { clearProvider() }
                }
                else -> result.notImplemented()
            }
        }
    }

    private fun readRevocation(file: File): String? {
        if (!file.isFile || file.length() != 129L) return null
        return runCatching { file.readText() }.getOrNull()?.takeIf(revocationPattern::matches)
    }

    private fun queueRevocation(proof: String): Boolean {
        check(pendingRevocations.isDirectory || pendingRevocations.mkdirs())
        File(pendingRevocations, proof.substringBefore('.')).writeText(proof)
        return true
    }

    private fun supported(): Boolean {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.P) return false
        return try {
            val services = application.packageManager.getPackageInfo("com.google.android.gms", 0)
            services.longVersionCode >= 242_200_000L
        } catch (_: PackageManager.NameNotFoundException) {
            false
        }
    }

    private fun eligible(): Boolean =
        supported() && application.getSystemService(KeyguardManager::class.java)?.isDeviceSecure == true

    private fun perform(result: MethodChannel.Result, action: suspend () -> Any?) {
        val started = revision
        scope.launch {
            val value = try {
                withTimeoutOrNull(12_000L) {
                    operations.withLock { if (started == revision) action() else null }
                }
            } catch (error: CancellationException) {
                throw error
            } catch (_: Exception) {
                null
            }
            result.success(if (started == revision) value else null)
        }
    }

    private suspend fun create(options: String): String? {
        // Only a new, authenticated enrollment challenge can replace the app-scoped key.
        credentials.clearCredentialState(ClearCredentialStateRequest(ClearCredentialStateRequest.TYPE_CLEAR_RESTORE_CREDENTIAL))
        pendingClear.delete()
        val response = try {
            credentials.createCredential(application, CreateRestoreCredentialRequest(options))
        } catch (_: E2eeUnavailableException) {
            credentials.createCredential(application, CreateRestoreCredentialRequest(options, isCloudBackupEnabled = false))
        }
        return (response as? CreateRestoreCredentialResponse)?.responseJson
    }

    private suspend fun get(options: String): String? {
        val response = credentials.getCredential(application, GetCredentialRequest(listOf(GetRestoreCredentialOption(options))))
        return (response.credential as? RestoreCredential)?.authenticationResponseJson
    }

    private suspend fun clearProvider(): Boolean {
        if (!supported()) return false
        var cleared = true
        for (request in listOf(ClearCredentialStateRequest(),
            ClearCredentialStateRequest(ClearCredentialStateRequest.TYPE_CLEAR_RESTORE_CREDENTIAL))) {
            try {
                credentials.clearCredentialState(request)
            } catch (error: CancellationException) {
                throw error
            } catch (_: Exception) {
                cleared = false
            }
        }
        if (cleared) pendingClear.delete()
        return cleared
    }

    fun dispose() {
        channel.setMethodCallHandler(null)
        scope.cancel()
    }
}
