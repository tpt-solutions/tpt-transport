<?php

namespace Tests\Unit\Core;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use TPT\Core\Validator;

#[CoversClass(Validator::class)]
class ValidatorTest extends TestCase
{
    private Validator $validator;

    protected function setUp(): void
    {
        $this->validator = new Validator();
    }

    public function testRequiredValidationPassesWithValue()
    {
        $data = ['name' => 'John Doe'];
        $rules = ['name' => 'required'];

        $result = $this->validator->validate($data, $rules);

        $this->assertTrue($result);
        $this->assertEmpty($this->validator->errors());
    }

    public function testRequiredValidationFailsWithoutValue()
    {
        $data = ['name' => ''];
        $rules = ['name' => 'required'];

        $result = $this->validator->validate($data, $rules);

        $this->assertFalse($result);
        $this->assertArrayHasKey('name', $this->validator->errors());
        $this->assertContains('The name field is required', $this->validator->errors()['name']);
    }

    public function testEmailValidationPassesWithValidEmail()
    {
        $data = ['email' => 'john@example.com'];
        $rules = ['email' => 'email'];

        $result = $this->validator->validate($data, $rules);

        $this->assertTrue($result);
        $this->assertEmpty($this->validator->errors());
    }

    public function testEmailValidationFailsWithInvalidEmail()
    {
        $data = ['email' => 'invalid-email'];
        $rules = ['email' => 'email'];

        $result = $this->validator->validate($data, $rules);

        $this->assertFalse($result);
        $this->assertArrayHasKey('email', $this->validator->errors());
        $this->assertContains('The email field must be a valid email address', $this->validator->errors()['email']);
    }

    public function testMinLengthValidationPassesWithValidLength()
    {
        $data = ['password' => '123456'];
        $rules = ['password' => 'min:6'];

        $result = $this->validator->validate($data, $rules);

        $this->assertTrue($result);
        $this->assertEmpty($this->validator->errors());
    }

    public function testMinLengthValidationFailsWithInvalidLength()
    {
        $data = ['password' => '123'];
        $rules = ['password' => 'min:6'];

        $result = $this->validator->validate($data, $rules);

        $this->assertFalse($result);
        $this->assertArrayHasKey('password', $this->validator->errors());
        $this->assertContains('The password field must be at least 6 characters', $this->validator->errors()['password']);
    }

    public function testMaxLengthValidationPassesWithValidLength()
    {
        $data = ['name' => 'John'];
        $rules = ['name' => 'max:10'];

        $result = $this->validator->validate($data, $rules);

        $this->assertTrue($result);
        $this->assertEmpty($this->validator->errors());
    }

    public function testMaxLengthValidationFailsWithInvalidLength()
    {
        $data = ['name' => 'This is a very long name that exceeds the maximum length'];
        $rules = ['name' => 'max:10'];

        $result = $this->validator->validate($data, $rules);

        $this->assertFalse($result);
        $this->assertArrayHasKey('name', $this->validator->errors());
        $this->assertContains('The name field must not exceed 10 characters', $this->validator->errors()['name']);
    }

    public function testNumericValidationPassesWithNumber()
    {
        $data = ['age' => '25'];
        $rules = ['age' => 'numeric'];

        $result = $this->validator->validate($data, $rules);

        $this->assertTrue($result);
        $this->assertEmpty($this->validator->errors());
    }

    public function testNumericValidationFailsWithNonNumeric()
    {
        $data = ['age' => 'twenty-five'];
        $rules = ['age' => 'numeric'];

        $result = $this->validator->validate($data, $rules);

        $this->assertFalse($result);
        $this->assertArrayHasKey('age', $this->validator->errors());
        $this->assertContains('The age field must be a number', $this->validator->errors()['age']);
    }

    public function testInValidationPassesWithValidValue()
    {
        $data = ['status' => 'active'];
        $rules = ['status' => 'in:active,inactive,pending'];

        $result = $this->validator->validate($data, $rules);

        $this->assertTrue($result);
        $this->assertEmpty($this->validator->errors());
    }

    public function testInValidationFailsWithInvalidValue()
    {
        $data = ['status' => 'unknown'];
        $rules = ['status' => 'in:active,inactive,pending'];

        $result = $this->validator->validate($data, $rules);

        $this->assertFalse($result);
        $this->assertArrayHasKey('status', $this->validator->errors());
        $this->assertContains('The status field must be one of: active, inactive, pending', $this->validator->errors()['status']);
    }

    public function testMultipleRulesValidation()
    {
        $data = ['email' => 'john@example.com', 'password' => '123456'];
        $rules = ['email' => 'required|email', 'password' => 'required|min:6'];

        $result = $this->validator->validate($data, $rules);

        $this->assertTrue($result);
        $this->assertEmpty($this->validator->errors());
    }

    public function testMultipleRulesValidationWithFailure()
    {
        $data = ['email' => 'invalid-email', 'password' => '123'];
        $rules = ['email' => 'required|email', 'password' => 'required|min:6'];

        $result = $this->validator->validate($data, $rules);

        $this->assertFalse($result);
        $this->assertArrayHasKey('email', $this->validator->errors());
        $this->assertArrayHasKey('password', $this->validator->errors());
    }

    public function testCustomErrorMessages()
    {
        $data = ['name' => ''];
        $rules = ['name' => 'required'];
        $messages = ['name.required' => 'Custom error message for name'];

        $result = $this->validator->validate($data, $rules, $messages);

        $this->assertFalse($result);
        $this->assertArrayHasKey('name', $this->validator->errors());
        $this->assertContains('Custom error message for name', $this->validator->errors()['name']);
    }
}
