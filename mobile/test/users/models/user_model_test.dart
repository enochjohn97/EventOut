import 'package:flutter_test/flutter_test.dart';
import 'package:eventra_mobile/users/models/user_model.dart';

void main() {
  test(
    'profile completion does not require optional personal or address data',
    () {
      const user = UserModel(
        id: 1,
        name: 'EventOut Reviewer',
        email: 'reviewer@example.com',
        phone: '08012345678',
      );

      expect(user.isProfileComplete, isTrue);
    },
  );

  test('profile completion still requires a phone number', () {
    const user = UserModel(
      id: 1,
      name: 'EventOut Reviewer',
      email: 'reviewer@example.com',
    );

    expect(user.isProfileComplete, isFalse);
  });
}
