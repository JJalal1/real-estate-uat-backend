import Flutter
import GoogleMaps
import UIKit

@main
@objc class AppDelegate: FlutterAppDelegate, FlutterImplicitEngineDelegate {
  private var coreBridge: AqerCoreBridge?
  private var mediaBridge: AqerMediaBridge?
  private var videoBridge: AqariVideoBridge?
  private var speechBridge: AqerSpeechBridge?
  private var pushBridge: AqerPushBridge?
  private var mapChannel: FlutterMethodChannel?
  private var googleMapsConfigured: Bool?

  override func application(
    _ application: UIApplication,
    didFinishLaunchingWithOptions launchOptions: [UIApplication.LaunchOptionsKey: Any]?
  ) -> Bool {
    pushBridge = AqerPushBridge(sessionToken: AqerCoreBridge.persistedSessionToken)
    return super.application(application, didFinishLaunchingWithOptions: launchOptions)
  }

  func didInitializeImplicitFlutterEngine(_ engineBridge: FlutterImplicitEngineBridge) {
    GeneratedPluginRegistrant.register(with: engineBridge.pluginRegistry)
    let messenger = engineBridge.applicationRegistrar.messenger()
    engineBridge.pluginRegistry.registrar(forPlugin: "AqariListingVideo")?
      .register(AqariVideoViewFactory(messenger: messenger), withId: "aqer/listing-video")
    let channel = FlutterMethodChannel(
      name: "real_estate/maps",
      binaryMessenger: messenger
    )
    channel.setMethodCallHandler { [weak self] call, result in
      if call.method == "isGoogleMapsConfigured" {
        result(self?.configureGoogleMaps() ?? false)
      } else {
        result(FlutterMethodNotImplemented)
      }
    }
    mapChannel = channel
  }

  private func configureGoogleMaps() -> Bool {
    if let googleMapsConfigured { return googleMapsConfigured }
    let value = Bundle.main.object(forInfoDictionaryKey: "AqerGoogleMapsAPIKey") as? String
    let key = value?.trimmingCharacters(in: .whitespacesAndNewlines) ?? ""
    let configured = !key.isEmpty && !key.hasPrefix("$(") && GMSServices.provideAPIKey(key)
    googleMapsConfigured = configured
    return configured
  }

  fileprivate func configureBridges(controller: FlutterViewController) {
    let core = AqerCoreBridge(controller: controller)
    core.onSessionChanged = { [weak self] token in self?.pushBridge?.sessionChanged(token) }
    coreBridge = core
    mediaBridge = AqerMediaBridge(controller: controller)
    videoBridge = AqariVideoBridge(controller: controller)
    speechBridge = AqerSpeechBridge(controller: controller)
    pushBridge?.attach(controller: controller)
  }

  override func application(
    _ application: UIApplication,
    didRegisterForRemoteNotificationsWithDeviceToken deviceToken: Data
  ) {
    pushBridge?.registeredAPNSToken(deviceToken)
    super.application(application, didRegisterForRemoteNotificationsWithDeviceToken: deviceToken)
  }

  override func application(
    _ application: UIApplication,
    didFailToRegisterForRemoteNotificationsWithError error: Error
  ) {
    pushBridge?.failedAPNSRegistration()
    super.application(application, didFailToRegisterForRemoteNotificationsWithError: error)
  }

  override func application(
    _ application: UIApplication,
    didReceiveRemoteNotification userInfo: [AnyHashable: Any],
    fetchCompletionHandler completionHandler: @escaping (UIBackgroundFetchResult) -> Void
  ) {
    guard let pushBridge else {
      completionHandler(.noData)
      return
    }
    pushBridge.receivedRemoteNotification(userInfo, completion: completionHandler)
  }
}

class AqerFlutterViewController: FlutterViewController {
  override func viewDidLoad() {
    (UIApplication.shared.delegate as? AppDelegate)?.configureBridges(controller: self)
    super.viewDidLoad()
  }
}
