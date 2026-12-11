<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ __('Setup - Install AxisOne Skip') }}</title>
    <link rel="icon" href="/favicon.ico" sizes="any">
    <link rel="icon" type="image/png" sizes="32x32" href="/favicon-32.png">
    <link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="bg-gradient-to-br from-blue-50 to-indigo-100 min-h-screen flex items-center justify-center p-4">
    <div class="w-full max-w-2xl">
        <div class="text-center mb-8">
            <img src="/logo_open_mes.png" alt="AxisOne Skip" class="h-16 md:h-20 mx-auto mb-2">
            <h1 class="text-2xl font-bold text-gray-800">{{ __('Welcome to AxisOne Skip!') }}</h1>
            <p class="text-gray-600 mt-2">{{ __('Step 1 of 3: Basic Configuration') }}</p>
        </div>

        <div class="bg-white rounded-lg shadow-xl p-8">
            <h2 class="text-2xl font-bold text-gray-800 mb-6">{{ __('Basic Configuration') }}</h2>

            @if($errors->any())
                <div class="mb-6 p-4 bg-red-100 border border-red-400 text-red-700 rounded-lg">
                    <ul class="list-disc list-inside">
                        @foreach($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <form method="POST" action="{{ route('install.environment.setup') }}" x-data="{ loading: false }" @submit="loading = true">
                @csrf

                <div class="mb-4">
                    <label for="app_name" class="form-label">{{ __('Site Name') }}</label>
                    <input
                        type="text"
                        id="app_name"
                        name="app_name"
                        value="{{ old('app_name', 'AxisOne Skip') }}"
                        class="form-input w-full"
                        required
                    >
                    <p class="text-sm text-gray-500 mt-1">{{ __('The name of your manufacturing site') }}</p>
                </div>

                <div class="mb-6">
                    <label for="app_url" class="form-label">{{ __('Site URL') }}</label>
                    <input
                        type="url"
                        id="app_url"
                        name="app_url"
                        value="{{ old('app_url', 'http://localhost') }}"
                        class="form-input w-full"
                        required
                    >
                    <p class="text-sm text-gray-500 mt-1">{{ __('The URL where AxisOne Skip will be accessed') }}</p>
                </div>

                <div class="mb-6">
                    <label for="app_timezone" class="form-label">{{ __('Plant Timezone') }}</label>
                    <select id="app_timezone" name="app_timezone" class="form-input w-full" required>
                        @foreach($timezones as $region => $identifiers)
                            <optgroup label="{{ $region }}">
                                @foreach($identifiers as $identifier)
                                    <option value="{{ $identifier }}" @selected(old('app_timezone', $currentTimezone) === $identifier)>
                                        {{ $identifier }}
                                    </option>
                                @endforeach
                            </optgroup>
                        @endforeach
                    </select>
                    <p class="text-sm text-gray-500 mt-1">
                        Used for every timestamp, report boundary and shift edge. Set the
                        timezone of the plant, not of the server — otherwise a day's report
                        covers different hours than the shift that was worked. You can change
                        it later in Settings &rarr; System, without reinstalling.
                    </p>
                </div>

                <div class="bg-blue-50 border border-blue-200 rounded-lg p-4 mb-6">
                    <p class="text-blue-800 text-sm">
                        <strong>{{ __('Note:') }}</strong> This will create the configuration file and prepare the system for database setup.
                    </p>
                </div>

                <div class="flex justify-end">
                    <button
                        type="submit"
                        class="btn-touch btn-primary"
                        :disabled="loading"
                        :class="{ 'opacity-50 cursor-not-allowed': loading }"
                    >
                        <span x-show="!loading">{{ __('Continue') }}</span>
                        <span x-show="loading">{{ __('Setting up...') }}</span>
                    </button>
                </div>
            </form>
        </div>
    </div>
</body>
</html>
