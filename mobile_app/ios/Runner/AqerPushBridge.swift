import CryptoKit
import FirebaseCore
import FirebaseMessaging
import Flutter
import UIKit
import UserNotifications
#if canImport(FirebaseAppCheck)
import FirebaseAppCheck
#endif
#if canImport(FirebaseAnalytics)
import FirebaseAnalytics
#endif
#if canImport(FirebaseCrashlytics)
import FirebaseCrashlytics
#endif
#if canImport(FirebasePerformance)
import FirebasePerformance
#endif

/// Data-only APNs notifications become generic local alerts after the active
/// account and the server-confirmed registration have both been checked.
final class AqerPushBridge: NSObject, MessagingDelegate, UNUserNotificationCenterDelegate {
  private struct Binding: Codable {
    var session: String?
    var optedIn = false
    var recipient: String?
    var registrationHash: String?
    var candidateHash: String?
    var generation = UUID().uuidString
    var seen: [String] = []

    static let storageKey = "aqer.push.binding.v1"
  }

  private struct Registration {
    let id = UUID()
    let session: String
    let requested: Bool
    let result: FlutterResult
    var permissionConfirmed = false
    var readingToken = false
  }

  private struct Envelope {
    let id: String
    let recipient: String
    let registrationHash: String
    let route: String

    init?(_ data: [AnyHashable: Any]) {
      guard let id = data["notification_id"] as? String, Self.validID(id),
            let recipient = data["recipient_id"] as? String, Self.validID(recipient),
            let hash = data["registration_hash"] as? String,
            hash.range(of: #"\A[a-f0-9]{64}\z"#, options: .regularExpression) != nil,
            let route = data["route"] as? String, Self.allowedRoute(route) else { return nil }
      self.id = id
      self.recipient = recipient
      self.registrationHash = hash
      self.route = route
    }

    var userInfo: [String: String] {
      ["notification_id": id, "recipient_id": recipient,
       "registration_hash": registrationHash, "route": route]
    }

    static func validID(_ value: String) -> Bool {
      value.range(of: #"\A[1-9][0-9]{0,18}\z"#, options: .regularExpression) != nil
    }

    private static func allowedRoute(_ route: String) -> Bool {
      let entity = #"\A/(properties|messages|support/internal|support/workspace/tasks|admin/general-manager/decisions|broker/deals|finance/receivables)/[1-9][0-9]{0,18}\z"#
      return route == "/notifications" || route.range(of: entity, options: .regularExpression) != nil ||
        route.range(of: #"\A/support\?case=[1-9][0-9]{0,18}\z"#, options: .regularExpression) != nil
    }
  }

  private var channel: FlutterMethodChannel?
  private let sessionToken: () throws -> String?
  private let options: FirebaseOptions?
  private let defaults = UserDefaults.standard
  private let notifications = UNUserNotificationCenter.current()
  private let installationID: String
  private var binding: Binding
  private var registration: Registration?
  private var pendingRoute: Envelope?
  private var activeMessaging: Messaging?
  private var deletingToken = false
  private var apnsToken: Data?

  init(sessionToken: @escaping () throws -> String?) {
    self.sessionToken = sessionToken
    self.options = Self.firebaseOptions()
    let defaults = UserDefaults.standard
    let installationKey = "aqer.push.installation-id"
    if let stored = defaults.string(forKey: installationKey), UUID(uuidString: stored) != nil {
      self.installationID = stored
    } else {
      let fresh = UUID().uuidString
      defaults.set(fresh, forKey: installationKey)
      self.installationID = fresh
    }
    self.binding = defaults.data(forKey: Binding.storageKey)
      .flatMap { try? PropertyListDecoder().decode(Binding.self, from: $0) } ?? Binding()
    super.init()
    notifications.delegate = self
  }

  func attach(controller: FlutterViewController) {
    channel?.setMethodCallHandler(nil)
    let channel = FlutterMethodChannel(name: "real_estate/push", binaryMessenger: controller.binaryMessenger)
    self.channel = channel
    let signals = FlutterMethodChannel(name: "real_estate/firebase_signals", binaryMessenger: controller.binaryMessenger)
    signals.setMethodCallHandler { [weak self] call, result in
      guard let self else { result(nil); return }
      self.firebaseSignal(call, result: result)
    }
    channel.setMethodCallHandler { [weak self] call, result in
      guard let self else {
        result(FlutterError(code: "PUSH_UNAVAILABLE", message: "Push is unavailable.", details: nil))
        return
      }
      self.handle(call, result: result)
    }
  }

  private static func firebaseOptions() -> FirebaseOptions? {
    guard let url = Bundle.main.url(forResource: "GoogleService-Info", withExtension: "plist"),
          let bytes = try? Data(contentsOf: url),
          let plist = (try? PropertyListSerialization.propertyList(from: bytes, options: [], format: nil)) as? [String: Any],
          let bundle = Bundle.main.bundleIdentifier,
          plist["BUNDLE_ID"] as? String == bundle,
          let appID = plist["GOOGLE_APP_ID"] as? String, !appID.isEmpty,
          let project = plist["PROJECT_ID"] as? String, !project.isEmpty,
          let sender = plist["GCM_SENDER_ID"] as? String, !sender.isEmpty,
          let key = plist["API_KEY"] as? String, !key.isEmpty else { return nil }
    return FirebaseOptions(contentsOfFile: url.path)
  }

  private func firebaseSignal(_ call: FlutterMethodCall, result: @escaping FlutterResult) {
    if call.method == "appCheckDebugConfig" {
      guard let options, let project = options.projectID, let key = options.apiKey,
            let bundle = Bundle.main.bundleIdentifier else { result(nil); return }
      result(["projectId": project, "appId": options.googleAppID, "apiKey": key, "iosBundle": bundle])
      return
    }
    if call.method == "appCheckToken" {
      #if canImport(FirebaseAppCheck)
      if Bundle.main.object(forInfoDictionaryKey: "AqerFirebaseAppCheck") as? Bool == true,
         messaging() != nil {
        AppCheck.appCheck().token(forcingRefresh: false) { token, _ in result(token?.token) }
        return
      }
      #endif
      result(nil)
      return
    }
    guard Bundle.main.object(forInfoDictionaryKey: "AqerFirebaseDiagnostics") as? Bool == true,
          messaging() != nil else { result(nil); return }
    let args = call.arguments as? [String: Any] ?? [:]
    let name = args["signal"] as? String ?? ""
    let smoke = "aqer_uat_smoke"
    var recorded = false
    switch call.method {
    case "event":
      #if canImport(FirebaseAnalytics)
      if name == "aqer_notification_opened" || name == smoke {
        Analytics.setAnalyticsCollectionEnabled(true)
        Analytics.logEvent(name, parameters: nil)
        recorded = true
      }
      #endif
    case "trace":
      #if canImport(FirebasePerformance)
      let allowed = ["aqer_startup", "aqer_notification_inbox", "aqer_notification_opened", "aqer_availability_update", smoke]
      if allowed.contains(name), let elapsed = args["milliseconds"] as? Int, (0...120000).contains(elapsed) {
        Performance.sharedInstance().isDataCollectionEnabled = true
        Performance.sharedInstance().isInstrumentationEnabled = false
        if let trace = Performance.startTrace(name: name) {
          trace.setValue(Int64(elapsed), forMetric: "elapsed_ms")
          trace.stop()
          recorded = true
        }
      }
      #endif
    case "error":
      #if canImport(FirebaseCrashlytics)
      if ["aqer_framework_failure", "aqer_platform_failure", smoke].contains(name) {
        Crashlytics.crashlytics().setCrashlyticsCollectionEnabled(true)
        Crashlytics.crashlytics().record(error: NSError(domain: name, code: 1, userInfo: nil))
        recorded = true
      }
      #endif
    default:
      result(FlutterMethodNotImplemented)
      return
    }
    result(recorded)
  }

  private func messaging() -> Messaging? {
    if let activeMessaging { return activeMessaging }
    guard let options else { return nil }
    if let defaultApp = FirebaseApp.app() {
      guard defaultApp.options.googleAppID == options.googleAppID else { return nil }
    } else {
      #if canImport(FirebaseAppCheck)
      if Bundle.main.object(forInfoDictionaryKey: "AqerFirebaseAppCheck") as? Bool == true {
        AppCheck.setAppCheckProviderFactory(AqerAttestationFactory())
      }
      #endif
      FirebaseApp.configure(options: options)
    }
    let instance = Messaging.messaging()
    instance.isAutoInitEnabled = false
    instance.delegate = self
    instance.apnsToken = apnsToken
    activeMessaging = instance
    return instance
  }

  private func handle(_ call: FlutterMethodCall, result: @escaping FlutterResult) {
    let arguments = (call.arguments as? [String: Any]) ?? [:]
    switch call.method {
    case "isConfigured": result(options != nil)
    case "currentRegistration", "requestRegistration":
      register(supplied: arguments["session_token"] as? String,
               requested: call.method == "requestRegistration", result: result)
    case "confirmRegistration": confirm(arguments, result: result)
    case "deleteToken":
      revoke()
      result(status(granted: false))
    case "consumeRoute", "consumeNotification":
      let envelope = pendingRoute
      pendingRoute = nil
      authorization { [weak self] granted in
        guard let self, let envelope, granted, self.allows(envelope) else { result(nil); return }
        result(call.method == "consumeNotification" ? envelope.id : envelope.route)
      }
    default: result(FlutterMethodNotImplemented)
    }
  }

  func sessionChanged(_ token: String?) {
    let session = token.flatMap { $0.isEmpty ? nil : Self.digest($0) }
    guard binding.session != session else { return }
    revoke()
    binding.session = session
    saveBinding()
  }

  func registeredAPNSToken(_ token: Data) {
    apnsToken = token
    activeMessaging?.apnsToken = token
    if let id = registration?.id { loadFCMToken(id: id) }
  }

  func failedAPNSRegistration() {
    guard let id = registration?.id else { return }
    complete(id: id, value: unavailable())
  }

  private func register(supplied: String?, requested: Bool, result: @escaping FlutterResult) {
    guard options != nil, let supplied, !supplied.isEmpty,
          let actual = try? sessionToken(), actual == supplied else {
      result(status(granted: false))
      return
    }
    sessionChanged(actual)
    guard requested || binding.optedIn else { result(status(granted: false)); return }
    guard registration == nil else {
      result(FlutterError(code: "PUSH_REGISTRATION_BUSY", message: "A registration is already in progress.", details: nil))
      return
    }
    let request = Registration(session: Self.digest(actual), requested: requested, result: result)
    registration = request
    notifications.getNotificationSettings { [weak self] settings in
      DispatchQueue.main.async {
        guard let self, self.isCurrent(request.id) else { return }
        if Self.isAuthorized(settings.authorizationStatus) {
          self.beginTokenRegistration(id: request.id)
        } else if requested && settings.authorizationStatus == .notDetermined {
          self.notifications.requestAuthorization(options: [.alert, .sound]) { granted, _ in
            DispatchQueue.main.async {
              guard self.isCurrent(request.id) else { return }
              if granted { self.beginTokenRegistration(id: request.id) }
              else { self.denied(id: request.id) }
            }
          }
        } else {
          self.denied(id: request.id)
        }
      }
    }
  }

  private func beginTokenRegistration(id: UUID) {
    guard isCurrent(id) else { return }
    registration?.permissionConfirmed = true
    DispatchQueue.main.asyncAfter(deadline: .now() + 15) { [weak self] in
      guard let self, self.registration?.id == id else { return }
      self.complete(id: id, value: self.unavailable())
    }
    loadFCMToken(id: id)
  }

  private func loadFCMToken(id: UUID) {
    guard isCurrent(id), registration?.permissionConfirmed == true, !deletingToken,
          registration?.readingToken == false else { return }
    guard let messaging = messaging() else { complete(id: id, value: unavailable()); return }
    guard apnsToken != nil else { UIApplication.shared.registerForRemoteNotifications(); return }
    registration?.readingToken = true
    messaging.token { [weak self] token, _ in
      DispatchQueue.main.async {
        guard let self, self.isCurrent(id), let request = self.registration else { return }
        guard let token = token?.trimmingCharacters(in: .whitespacesAndNewlines), (20...4096).contains(token.count) else {
          self.complete(id: id, value: self.unavailable())
          return
        }
        self.authorization { granted in
          guard self.isCurrent(id) else { return }
          guard granted else { self.denied(id: id); return }
          if request.requested { self.binding.optedIn = true }
          guard self.binding.optedIn else { self.complete(id: id, value: self.status(granted: false)); return }
          let candidate = Self.digest(token)
          if self.binding.candidateHash != candidate { self.clearReceipt() }
          self.binding.candidateHash = candidate
          self.saveBinding()
          var response = self.status(granted: true)
          response["token"] = token
          response["generation"] = self.binding.generation
          self.complete(id: id, value: response)
        }
      }
    }
  }

  private func confirm(_ arguments: [String: Any], result: @escaping FlutterResult) {
    guard let token = arguments["token"] as? String, (20...4096).contains(token.count),
          let recipient = arguments["user_id"] as? String, Envelope.validID(recipient),
          let generation = arguments["generation"] as? String,
          let supplied = arguments["session_token"] as? String else { result(false); return }
    authorization { [weak self] granted in
      guard let self, granted, self.binding.optedIn, self.binding.generation == generation,
            let actual = try? self.sessionToken(), actual == supplied,
            self.binding.session == Self.digest(actual),
            self.binding.candidateHash == Self.digest(token) else { result(false); return }
      self.binding.recipient = recipient
      self.binding.registrationHash = Self.digest(token)
      self.saveBinding()
      result(true)
    }
  }

  private func revoke() {
    binding.optedIn = false
    let hadRegistration = binding.candidateHash != nil || registration != nil
    clearReceipt()
    saveBinding()
    if let id = registration?.id { complete(id: id, value: status(granted: false)) }
    guard hadRegistration, !deletingToken, let messaging = messaging() else { return }
    deletingToken = true
    messaging.deleteToken { [weak self] _ in
      DispatchQueue.main.async {
        guard let self else { return }
        self.deletingToken = false
        if let id = self.registration?.id { self.loadFCMToken(id: id) }
      }
    }
  }

  private func denied(id: UUID) {
    clearReceipt()
    saveBinding()
    complete(id: id, value: status(granted: false))
  }

  private func clearReceipt() {
    let prefix = identifierPrefix
    let identifiers = binding.seen.map { prefix + $0 }
    notifications.removePendingNotificationRequests(withIdentifiers: identifiers)
    notifications.removeDeliveredNotifications(withIdentifiers: identifiers)
    notifications.getDeliveredNotifications { [notifications] entries in
      let matching = entries.map { $0.request.identifier }.filter { $0.hasPrefix(prefix) }
      notifications.removeDeliveredNotifications(withIdentifiers: matching)
    }
    binding.recipient = nil
    binding.registrationHash = nil
    binding.candidateHash = nil
    binding.generation = UUID().uuidString
    binding.seen = []
    pendingRoute = nil
  }

  private func currentSession() -> String? {
    guard let token = try? sessionToken(), !token.isEmpty else { return nil }
    return Self.digest(token)
  }

  private func isCurrent(_ id: UUID) -> Bool {
    guard let request = registration, request.id == id else { return false }
    return currentSession() == request.session && binding.session == request.session
  }

  private func complete(id: UUID, value: Any?) {
    guard let request = registration, request.id == id else { return }
    registration = nil
    request.result(value)
  }

  private func status(granted: Bool) -> [String: Any] {
    ["configured": options != nil, "granted": granted, "installation_id": installationID]
  }

  private func unavailable() -> FlutterError {
    FlutterError(code: "PUSH_TOKEN_FAILED", message: "Device registration is unavailable.", details: nil)
  }

  private func saveBinding() {
    if let encoded = try? PropertyListEncoder().encode(binding) {
      defaults.set(encoded, forKey: Binding.storageKey)
    }
  }

  private static func digest(_ value: String) -> String {
    SHA256.hash(data: Data(value.utf8)).map { String(format: "%02x", $0) }.joined()
  }

  private static func isAuthorized(_ status: UNAuthorizationStatus) -> Bool {
    if #available(iOS 14.0, *), status == .ephemeral { return true }
    return status == .authorized || status == .provisional
  }

  private func authorization(_ completion: @escaping (Bool) -> Void) {
    notifications.getNotificationSettings { settings in
      DispatchQueue.main.async { completion(Self.isAuthorized(settings.authorizationStatus)) }
    }
  }

  private func allows(_ envelope: Envelope) -> Bool {
    guard options != nil, let session = currentSession(), session == binding.session,
          binding.optedIn else { return false }
    return envelope.recipient == binding.recipient && envelope.registrationHash == binding.registrationHash
  }

  private var identifierPrefix: String { "aqer.push.\(binding.generation)." }

  func receivedRemoteNotification(_ userInfo: [AnyHashable: Any], completion: @escaping (UIBackgroundFetchResult) -> Void) {
    guard let aps = userInfo["aps"] as? [String: Any], aps.count == 1,
          (aps["content-available"] as? NSNumber)?.intValue == 1,
          let envelope = Envelope(userInfo) else { completion(.noData); return }
    authorization { [weak self] granted in
      guard let self, granted, self.allows(envelope), !self.binding.seen.contains(envelope.id) else {
        completion(.noData)
        return
      }
      let prefix = self.identifierPrefix
      let identifier = prefix + envelope.id
      self.binding.seen = Array((self.binding.seen + [envelope.id]).suffix(100))
      self.saveBinding()
      let content = UNMutableNotificationContent()
      content.title = "عقاري"
      content.body = "لديك إشعار جديد. افتح التطبيق لعرضه."
      content.sound = .default
      content.userInfo = envelope.userInfo
      self.notifications.add(UNNotificationRequest(identifier: identifier, content: content, trigger: nil)) { error in
        DispatchQueue.main.async {
          guard self.identifierPrefix == prefix, self.allows(envelope) else {
            self.notifications.removePendingNotificationRequests(withIdentifiers: [identifier])
            self.notifications.removeDeliveredNotifications(withIdentifiers: [identifier])
            completion(.noData)
            return
          }
          if error != nil {
            self.binding.seen.removeAll { $0 == envelope.id }
            self.saveBinding()
          }
          completion(error == nil ? .newData : .failed)
        }
      }
    }
  }

  func messaging(_ messaging: Messaging, didReceiveRegistrationToken token: String?) {
    guard let token, (20...4096).contains(token.count) else { return }
    DispatchQueue.main.async { [weak self] in
      guard let self, self.binding.optedIn, !self.deletingToken else { return }
      let previous = self.binding.candidateHash ?? self.binding.registrationHash
      guard let previous, previous != Self.digest(token) else { return }
      self.clearReceipt()
      self.saveBinding()
      if self.registration == nil { self.channel?.invokeMethod("registrationChanged", arguments: nil) }
    }
  }

  func userNotificationCenter(_ center: UNUserNotificationCenter, willPresent notification: UNNotification,
                              withCompletionHandler completion: @escaping (UNNotificationPresentationOptions) -> Void) {
    DispatchQueue.main.async { [weak self] in
      guard let self, let envelope = Envelope(notification.request.content.userInfo),
            notification.request.identifier == self.identifierPrefix + envelope.id,
            self.allows(envelope) else { completion([]); return }
      if #available(iOS 14.0, *) { completion([.banner, .list, .sound]) }
      else { completion([.alert, .sound]) }
    }
  }

  func userNotificationCenter(_ center: UNUserNotificationCenter, didReceive response: UNNotificationResponse,
                              withCompletionHandler completion: @escaping () -> Void) {
    DispatchQueue.main.async { [weak self] in
      defer { completion() }
      guard let self, response.actionIdentifier == UNNotificationDefaultActionIdentifier,
            let envelope = Envelope(response.notification.request.content.userInfo),
            response.notification.request.identifier == self.identifierPrefix + envelope.id,
            self.allows(envelope) else { return }
      self.pendingRoute = envelope
      self.channel?.invokeMethod("notificationOpened", arguments: nil)
    }
  }
}


#if canImport(FirebaseAppCheck)
private final class AqerAttestationFactory: NSObject, AppCheckProviderFactory {
  func createProvider(with app: FirebaseApp) -> AppCheckProvider? {
    let preferred: AppCheckProvider? = AppAttestProvider(app: app)
    return preferred ?? DeviceCheckProvider(app: app)
  }
}
#endif
