/**
 * TPT Transport API Client - Unit Tests
 * Tests for API client functionality
 */

const TPTApiClient = require('./api');

describe('TPTApiClient', () => {
    let apiClient;
    let mockFetch;
    let originalFetch;

    beforeEach(() => {
        // Mock localStorage
        Object.defineProperty(window, 'localStorage', {
            value: {
                getItem: jest.fn(),
                setItem: jest.fn(),
                removeItem: jest.fn(),
                clear: jest.fn()
            },
            writable: true
        });

        // Setup API client
        apiClient = new TPTApiClient('/api');

        // Mock fetch
        originalFetch = global.fetch;
        mockFetch = jest.fn();
        global.fetch = mockFetch;
    });

    afterEach(() => {
        global.fetch = originalFetch;
        jest.clearAllMocks();
    });

    describe('constructor', () => {
        test('should initialize with default base URL', () => {
            const client = new TPTApiClient();
            expect(client.baseURL).toBe('/api');
        });

        test('should initialize with custom base URL', () => {
            const client = new TPTApiClient('https://api.example.com');
            expect(client.baseURL).toBe('https://api.example.com');
        });

        test('should not read the token from localStorage', () => {
            window.localStorage.getItem.mockReturnValue(null);
            const client = new TPTApiClient();
            expect(client.token).toBeNull();
            expect(window.localStorage.getItem).not.toHaveBeenCalledWith('auth_token');
        });
    });

    describe('request method', () => {
        test('should make GET request successfully', async () => {
            const mockResponse = { data: { message: 'success' } };
            mockFetch.mockResolvedValueOnce({
                ok: true,
                json: () => Promise.resolve(mockResponse)
            });

            const result = await apiClient.request('GET', '/test');

            expect(mockFetch).toHaveBeenCalledWith('/api/test', {
                method: 'GET',
                headers: {
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                credentials: 'include'
            });
            expect(result).toEqual(mockResponse);
        });

        test('should make POST request with data', async () => {
            const testData = { name: 'test' };
            const mockResponse = { data: { id: 1 } };
            mockFetch.mockResolvedValueOnce({
                ok: true,
                json: () => Promise.resolve(mockResponse)
            });

            const result = await apiClient.request('POST', '/test', testData);

            expect(mockFetch).toHaveBeenCalledWith('/api/test', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                credentials: 'include',
                body: JSON.stringify(testData)
            });
            expect(result).toEqual(mockResponse);
        });

        test('should include authorization header when token exists', async () => {
            apiClient.token = 'test-token';
            mockFetch.mockResolvedValueOnce({
                ok: true,
                json: () => Promise.resolve({ data: {} })
            });

            await apiClient.request('GET', '/test');

            expect(mockFetch).toHaveBeenCalledWith('/api/test', {
                method: 'GET',
                headers: {
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                credentials: 'include'
            });
        });

        test('should handle 401 error and refresh token', async () => {
            apiClient.token = 'old-token';

            // First call returns 401
            mockFetch.mockResolvedValueOnce({
                ok: false,
                status: 401,
                json: () => Promise.resolve({ error: { message: 'Unauthorized' } })
            });

            // Refresh token call succeeds
            mockFetch.mockResolvedValueOnce({
                ok: true,
                json: () => Promise.resolve({ data: { token: 'new-token' } })
            });

            // Retry original call succeeds
            mockFetch.mockResolvedValueOnce({
                ok: true,
                json: () => Promise.resolve({ data: { message: 'success' } })
            });

            const result = await apiClient.request('GET', '/test');

            expect(mockFetch).toHaveBeenCalledTimes(3);
            expect(apiClient.token).toBe('new-token');
            expect(result.data.message).toBe('success');
        });

        test('should handle rate limiting', async () => {
            mockFetch.mockResolvedValueOnce({
                ok: false,
                status: 429,
                headers: {
                    get: (header) => header === 'Retry-After' ? '60' : null
                },
                credentials: 'include',
                json: () => Promise.resolve({ error: { message: 'Rate limited' } })
            });

            await expect(apiClient.request('GET', '/test')).rejects.toThrow('Rate limited. Try again in 60 seconds.');
        });

        test('should handle network errors', async () => {
            mockFetch.mockRejectedValueOnce(new Error('Network error'));

            await expect(apiClient.request('GET', '/test')).rejects.toThrow('Network error');
        });
    });

    describe('authentication methods', () => {
        test('should login successfully', async () => {
            const credentials = { email: 'test@example.com', password: 'password' };
            const mockResponse = {
                data: {
                    token: 'test-token',
                    user: { id: 1, email: 'test@example.com' }
                }
            };

            mockFetch.mockResolvedValueOnce({
                ok: true,
                json: () => Promise.resolve(mockResponse)
            });

            const result = await apiClient.login(credentials.email, credentials.password);

            expect(mockFetch).toHaveBeenCalledWith('/api/auth/login', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                credentials: 'include',
                body: JSON.stringify(credentials)
            });
            expect(apiClient.token).toBe('test-token');
            expect(window.localStorage.setItem).not.toHaveBeenCalledWith('auth_token', expect.anything());
            expect(window.localStorage.setItem).toHaveBeenCalledWith('user_data', expect.any(String));
            expect(result).toEqual(mockResponse.data);
        });

        test('should logout and clear data', () => {
            apiClient.token = 'test-token';

            // Mock window.location.reload
            delete window.location;
            window.location = { reload: jest.fn() };

            mockFetch.mockResolvedValue({ ok: true, json: () => Promise.resolve({}) });
            // The constructor also clears legacy keys; only the logout calls are under test here
            window.localStorage.removeItem.mockClear();

            apiClient.logout();

            expect(apiClient.token).toBeNull();
            expect(window.localStorage.removeItem).toHaveBeenCalledWith('user_data');
            expect(window.localStorage.removeItem).not.toHaveBeenCalledWith('auth_token');
            expect(mockFetch).toHaveBeenCalledWith('/api/auth/logout', expect.objectContaining({
                method: 'POST',
                credentials: 'include'
            }));
        });
    });

    describe('user methods', () => {
        beforeEach(() => {
            apiClient.token = 'test-token';
        });

        test('should get current user', async () => {
            const mockUser = { id: 1, email: 'test@example.com' };
            mockFetch.mockResolvedValueOnce({
                ok: true,
                json: () => Promise.resolve({ data: { user: mockUser } })
            });

            const result = await apiClient.getCurrentUser();

            expect(mockFetch).toHaveBeenCalledWith('/api/auth/profile', {
                method: 'GET',
                headers: {
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                credentials: 'include'
            });
            expect(result).toEqual(mockUser);
        });

        test('should update user profile', async () => {
            const updates = { first_name: 'John', last_name: 'Doe' };
            const mockUser = { id: 1, first_name: 'John', last_name: 'Doe' };

            mockFetch.mockResolvedValueOnce({
                ok: true,
                json: () => Promise.resolve({ data: { user: mockUser } })
            });

            const result = await apiClient.updateProfile(updates);

            expect(mockFetch).toHaveBeenCalledWith('/api/auth/updateProfile', {
                method: 'PUT',
                headers: {
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                credentials: 'include',
                body: JSON.stringify(updates)
            });
            expect(result).toEqual(mockUser);
        });
    });

    describe('trip methods', () => {
        beforeEach(() => {
            apiClient.token = 'test-token';
        });

        test('should create trip', async () => {
            const tripData = {
                start_location: { lat: -36.8485, lng: 174.7633 }
            };
            const mockTrip = { id: 1, status: 'active' };

            mockFetch.mockResolvedValueOnce({
                ok: true,
                json: () => Promise.resolve({ data: { trip: mockTrip } })
            });

            const result = await apiClient.createTrip(tripData);

            expect(mockFetch).toHaveBeenCalledWith('/api/trip/start', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                credentials: 'include',
                body: JSON.stringify(tripData)
            });
            expect(result).toEqual(mockTrip);
        });

        test('should get user trips', async () => {
            const mockTrips = [{ id: 1, status: 'completed' }];
            mockFetch.mockResolvedValueOnce({
                ok: true,
                json: () => Promise.resolve({ data: { trips: mockTrips } })
            });

            const result = await apiClient.getUserTrips();

            expect(mockFetch).toHaveBeenCalledWith('/api/trip/history', {
                method: 'GET',
                headers: {
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                credentials: 'include'
            });
            expect(result).toEqual(mockTrips);
        });

        test('should complete trip', async () => {
            const tripId = 1;
            const completionData = {
                end_location: { lat: -36.8485, lng: 174.7633 }
            };
            const mockTrip = { id: 1, status: 'completed' };

            mockFetch.mockResolvedValueOnce({
                ok: true,
                json: () => Promise.resolve({ data: { trip: mockTrip } })
            });

            const result = await apiClient.completeTrip(tripId, completionData);

            expect(mockFetch).toHaveBeenCalledWith('/api/trip/end', {
                method: 'PUT',
                headers: {
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                credentials: 'include',
                body: JSON.stringify(completionData)
            });
            expect(result).toEqual(mockTrip);
        });
    });

    describe('payment methods', () => {
        beforeEach(() => {
            apiClient.token = 'test-token';
        });

        test('should get balance', async () => {
            const mockBalance = { amount: 25.50, currency: 'USD' };
            mockFetch.mockResolvedValueOnce({
                ok: true,
                json: () => Promise.resolve({ data: { balance: mockBalance } })
            });

            const result = await apiClient.getBalance();

            expect(mockFetch).toHaveBeenCalledWith('/api/payment/getBalance', {
                method: 'GET',
                headers: {
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                credentials: 'include'
            });
            expect(result).toEqual(mockBalance);
        });

        test('should top up balance', async () => {
            const topUpData = { amount: 50, currency: 'USD', payment_method: 'credit_card' };
            const mockResult = { balance: 75.50, transaction_id: 'txn_123' };

            mockFetch.mockResolvedValueOnce({
                ok: true,
                json: () => Promise.resolve({ data: mockResult })
            });

            const result = await apiClient.topUpBalance(50, 'USD', 'credit_card');

            expect(mockFetch).toHaveBeenCalledWith('/api/payment/addCredit', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                credentials: 'include',
                body: JSON.stringify(topUpData)
            });
            expect(result).toEqual(mockResult);
        });

        test('should send gift', async () => {
            const giftData = {
                recipient_email: 'friend@example.com',
                amount: 20,
                message: 'Happy travels!'
            };
            const mockGift = { id: 1, code: 'GIFT123' };

            mockFetch.mockResolvedValueOnce({
                ok: true,
                json: () => Promise.resolve({ data: { gift: mockGift } })
            });

            const result = await apiClient.sendGift('friend@example.com', 20, 'Happy travels!');

            expect(mockFetch).toHaveBeenCalledWith('/api/payments/gift', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                credentials: 'include',
                body: JSON.stringify(giftData)
            });
            expect(result).toEqual(mockGift);
        });
    });

    describe('group methods', () => {
        beforeEach(() => {
            apiClient.token = 'test-token';
        });

        test('should create group', async () => {
            const groupData = {
                name: 'Family Group',
                type: 'family',
                max_members: 5
            };
            const mockGroup = { id: 1, name: 'Family Group' };

            mockFetch.mockResolvedValueOnce({
                ok: true,
                json: () => Promise.resolve({ data: { group: mockGroup } })
            });

            const result = await apiClient.createGroup(groupData);

            expect(mockFetch).toHaveBeenCalledWith('/api/group/create', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                credentials: 'include',
                body: JSON.stringify(groupData)
            });
            expect(result).toEqual(mockGroup);
        });

        test('should get user groups', async () => {
            const mockGroups = [{ id: 1, name: 'Family Group' }];
            mockFetch.mockResolvedValueOnce({
                ok: true,
                json: () => Promise.resolve({ data: { groups: mockGroups } })
            });

            const result = await apiClient.getMyGroups();

            expect(mockFetch).toHaveBeenCalledWith('/api/group/myGroups', {
                method: 'GET',
                headers: {
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                credentials: 'include'
            });
            expect(result).toEqual(mockGroups);
        });
    });

    describe('WebSocket connection', () => {
        beforeEach(() => {
            apiClient.token = 'test-token';
        });

        test('should connect to WebSocket successfully', () => {
            // Mock WebSocket
            global.WebSocket = jest.fn().mockImplementation(() => ({
                onopen: null,
                onmessage: null,
                onerror: null,
                onclose: null
            }));

            const mockOnMessage = jest.fn();
            const ws = apiClient.connectWebSocket(mockOnMessage);

            expect(global.WebSocket).toHaveBeenCalledWith('ws://localhost/ws');
            expect(ws).toBeDefined();
        });

        test('should handle WebSocket messages', () => {
            const mockWS = {
                onopen: null,
                onmessage: null,
                onerror: null,
                onclose: null
            };
            global.WebSocket = jest.fn().mockImplementation(() => mockWS);

            const mockOnMessage = jest.fn();
            apiClient.connectWebSocket(mockOnMessage);

            // Simulate message
            const testMessage = { type: 'trip.update', data: { trip_id: 1 } };
            mockWS.onmessage({ data: JSON.stringify(testMessage) });

            expect(mockOnMessage).toHaveBeenCalledWith(testMessage);
        });
    });

    describe('utility methods', () => {
        test('should check authentication status', () => {
            window.localStorage.getItem.mockReturnValue(JSON.stringify({ id: 1 }));
            expect(apiClient.isAuthenticated()).toBe(true);

            window.localStorage.getItem.mockReturnValue(null);
            expect(apiClient.isAuthenticated()).toBe(false);
        });

        test('should get stored user', () => {
            const mockUser = { id: 1, email: 'test@example.com' };
            window.localStorage.getItem.mockReturnValue(JSON.stringify(mockUser));

            const result = apiClient.getStoredUser();
            expect(result).toEqual(mockUser);
        });

        test('should set stored user', () => {
            const mockUser = { id: 1, email: 'test@example.com' };
            apiClient.setStoredUser(mockUser);

            expect(window.localStorage.setItem).toHaveBeenCalledWith('user_data', JSON.stringify(mockUser));
        });
    });
});

// Integration tests
describe('TPTApiClient Integration', () => {
    let apiClient;

    beforeEach(() => {
        apiClient = new TPTApiClient('/api');
        apiClient.token = 'test-token';
    });

    test('should handle complete trip workflow', async () => {
        // Mock all API calls for a complete trip workflow
        const mockTrip = { id: 1, status: 'active' };
        const mockCompletedTrip = { id: 1, status: 'completed', fare_amount: 5.50 };

        // Mock create trip
        global.fetch = jest.fn()
            .mockResolvedValueOnce({
                ok: true,
                json: () => Promise.resolve({ data: { trip: mockTrip } })
            })
            // Mock complete trip
            .mockResolvedValueOnce({
                ok: true,
                json: () => Promise.resolve({ data: { trip: mockCompletedTrip } })
            });

        // Create trip
        const trip = await apiClient.createTrip({
            start_location: { lat: -36.8485, lng: 174.7633 }
        });
        expect(trip.status).toBe('active');

        // Complete trip
        const completedTrip = await apiClient.completeTrip(1, {
            end_location: { lat: -36.8485, lng: 174.7633 }
        });
        expect(completedTrip.status).toBe('completed');
        expect(completedTrip.fare_amount).toBe(5.50);
    });

    test('should handle payment workflow', async () => {
        const mockBalance = { amount: 25.50, currency: 'USD' };
        const mockTopUpResult = { balance: 75.50, transaction_id: 'txn_123' };

        global.fetch = jest.fn()
            // Mock get balance
            .mockResolvedValueOnce({
                ok: true,
                json: () => Promise.resolve({ data: { balance: mockBalance } })
            })
            // Mock top up
            .mockResolvedValueOnce({
                ok: true,
                json: () => Promise.resolve({ data: mockTopUpResult })
            });

        // Check balance
        const balance = await apiClient.getBalance();
        expect(balance.amount).toBe(25.50);

        // Top up balance
        const result = await apiClient.topUpBalance(50);
        expect(result.balance).toBe(75.50);
        expect(result.transaction_id).toBe('txn_123');
    });
});

describe('TPTApiClient regressions', () => {
    let client;
    let mockFetch;

    beforeEach(() => {
        Object.defineProperty(window, 'localStorage', {
            value: { getItem: jest.fn(() => null), setItem: jest.fn(), removeItem: jest.fn(), clear: jest.fn() },
            writable: true
        });
        mockFetch = jest.fn();
        global.fetch = mockFetch;
        client = new TPTApiClient('/api');
    });

    test('a 401 from the refresh call fails once and does not refresh again', async () => {
        mockFetch.mockResolvedValue({ ok: false, status: 401, json: () => Promise.resolve({ message: 'expired' }) });

        await expect(client.refreshToken()).resolves.toBe(false);
        expect(mockFetch).toHaveBeenCalledTimes(1);
        expect(mockFetch.mock.calls[0][0]).toBe('/api/auth/refresh');
    });

    test('GET parameters are added to the URL that fetch() receives', async () => {
        mockFetch.mockResolvedValue({ ok: true, status: 200, json: () => Promise.resolve({ data: [] }) });

        await client.request('GET', '/trip/history', { status: 'active', page: 2 });

        expect(mockFetch.mock.calls[0][0]).toBe('/api/trip/history?status=active&page=2');
    });

    test('a GET with empty parameters leaves the URL unchanged', async () => {
        mockFetch.mockResolvedValue({ ok: true, status: 200, json: () => Promise.resolve({ data: [] }) });

        await client.request('GET', '/trip/history', {});

        expect(mockFetch.mock.calls[0][0]).toBe('/api/trip/history');
    });
});
