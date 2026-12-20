import 'package:dio/dio.dart';
import 'package:flutter/foundation.dart';
import 'package:sign_in_with_apple/sign_in_with_apple.dart';

import '../../core/network/api_client.dart';
import '../../core/network/api_exception.dart';
import '../../core/network/endpoint_resolver.dart';
import '../../core/storage/secure_storage.dart';
import '../models/user_model.dart';
import 'user_profile_service.dart';

/// Sign in with Apple credentials.
///
/// Fill these values in manually. The PHP API reads the same values from this
/// file (see `includes/helpers/apple-auth-helper.php`), so this is the only
/// place that holds the Apple Sign-In configuration.
///
/// For `privateKey` you can use a single-quoted string with `\n` escapes, or a
/// triple-quoted multi-line string.
class AppleAuthConfig {
  static const String teamId = '';
  static const String serviceId = '';
  static const String bundleId = 'com.eventout.mobile';
  static const String keyId = '';
  static const String privateKey = '';
  static const String privateKeyPath = '';
}

/// Sign in with Apple → backend session exchange.
///
/// Backend contract (`api/auth/apple-handler.php`): `POST /auth/apple` with
/// `{"identity_token": "...", "authorization_code": "...", "name": "...",
/// "email": "...", "intent": "user"}`.
class AppleAuthService {
  static final Dio _dio = ApiClient().dio;

  /// Interactive Sign in with Apple. Returns the EventOut user, or `null` when
  /// the user dismissed the Apple sheet (cancellation is not an error).
  ///
  /// Throws [ApiException] with a user-presentable message on failures.
  static Future<UserModel?> signIn() async {
    final AuthorizationCredentialAppleID credential;
    try {
      credential = await SignInWithApple.getAppleIDCredential(
        scopes: [
          AppleIDAuthorizationScopes.email,
          AppleIDAuthorizationScopes.fullName,
        ],
      );
    } on SignInWithAppleAuthorizationException catch (e) {
      if (e.code == AuthorizationErrorCode.canceled) {
        return null;
      }
      debugPrint('Apple sign-in authorization error: ${e.code} – ${e.message}');
      throw const ApiException(
        'Sign in with Apple could not be completed. Please try again.',
      );
    } catch (e) {
      debugPrint('Apple sign-in failed unexpectedly: $e');
      throw const ApiException(
        'Sign in with Apple failed unexpectedly. Please try again.',
      );
    }

    final identityToken = credential.identityToken;
    if (identityToken == null || identityToken.isEmpty) {
      throw const ApiException(
        'Apple did not return an identity token. Please try again.',
      );
    }

    // Apple only supplies givenName/familyName on the very first authorization.
    final nameParts = [
      credential.givenName?.trim() ?? '',
      credential.familyName?.trim() ?? '',
    ].where((part) => part.isNotEmpty).toList();
    final fullName = nameParts.join(' ');

    return exchangeCredentialWithBackend(
      identityToken: identityToken,
      authorizationCode: credential.authorizationCode,
      name: fullName.isNotEmpty ? fullName : null,
      email: credential.email,
    );
  }

  /// Exchanges an Apple identity token (+ optional first-login profile fields
  /// and authorization code) for an EventOut session token.
  static Future<UserModel> exchangeCredentialWithBackend({
    required String identityToken,
    String? authorizationCode,
    String? name,
    String? email,
    bool retried = false,
  }) async {
    final Response<dynamic> response;
    try {
      response = await _dio.post(
        '/auth/apple',
        data: {
          'identity_token': identityToken,
          if (authorizationCode != null && authorizationCode.isNotEmpty)
            'authorization_code': authorizationCode,
          if (name != null && name.isNotEmpty) 'name': name,
          if (email != null && email.isNotEmpty) 'email': email,
          'intent': 'user',
        },
      );
    } on DioException catch (error) {
      final connectionLost =
          error.type == DioExceptionType.connectionError ||
          error.type == DioExceptionType.connectionTimeout ||
          error.type == DioExceptionType.sendTimeout ||
          error.type == DioExceptionType.receiveTimeout;
      final statusCode = error.response?.statusCode;
      final body = error.response?.data;
      final contentType = (error.response?.headers.value('content-type') ?? '')
          .toLowerCase();
      final isHtml =
          contentType.contains('text/html') ||
          (body is String &&
              RegExp(
                r'^\s*<(?:!doctype\s+html|html\b)',
                caseSensitive: false,
              ).hasMatch(body));
      final unavailableHtml =
          isHtml && const [502, 503, 504].contains(statusCode);

      if ((connectionLost || unavailableHtml) && !retried) {
        final previousBaseUrl = _dio.options.baseUrl;
        final reResolved = await EndpointResolver.resolve(force: true);
        final originChanged = previousBaseUrl != _dio.options.baseUrl;
        if ((connectionLost && reResolved) ||
            (unavailableHtml && originChanged)) {
          return exchangeCredentialWithBackend(
            identityToken: identityToken,
            authorizationCode: authorizationCode,
            name: name,
            email: email,
            retried: true,
          );
        }
      }
      throw apiErrorFromDio(
        error,
        'EventOut could not complete Sign in with Apple.',
      );
    }

    final data = response.data is Map
        ? Map<String, dynamic>.from(response.data as Map)
        : <String, dynamic>{};
    final userJson = data['user'] is Map
        ? Map<String, dynamic>.from(data['user'] as Map)
        : null;
    final serverToken = data['token']?.toString();
    if (data['success'] != true || serverToken == null || userJson == null) {
      throw ApiException(
        data['message']?.toString() ??
            'EventOut could not complete Sign in with Apple.',
        statusCode: response.statusCode,
      );
    }

    await SecureStorage.saveToken(serverToken);
    try {
      final profile = await UserProfileService.getProfile();
      await SecureStorage.saveUser(profile.toJson());
      return profile;
    } on DioException catch (error) {
      throw apiErrorFromDio(error, 'Could not load your saved profile.');
    }
  }
}
